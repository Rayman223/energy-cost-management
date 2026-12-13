<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\ComponentKind;
use App\Domain\LoadWeighting;
use App\Domain\MonthlyIndexedPrice;
use App\Domain\SpotFormula;
use App\Domain\TariffCoverage;
use App\Domain\TariffGrid;
use App\Domain\TariffSegment;
use App\Repository\Contract\DynamicPriceRepositoryInterface;
use App\Repository\Contract\GasReadingRepositoryInterface;
use App\Repository\Contract\LegacyDailyRepositoryInterface;
use App\Repository\Contract\LoadProfileRepositoryInterface;
use App\Repository\Contract\MeterReadingRepositoryInterface;
use App\Repository\Contract\TariffRepositoryInterface;
use App\Repository\LoadProfileRepository;
use App\Support\Dates;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Orchestrates cost calculation for a given period using active tariff grids.
 *
 * Data flow:
 *  1. Fetch monthly/hourly deltas from the register model (ElectricityReadingRepository).
 *  2. Resolve active tariff grids from DB (TariffRepository).
 *  3. Delegate cost maths to TariffCalculatorService.
 *
 * Le taux de TVA vient TOUJOURS de la grille de la sous-période concernée
 * (`tariff_grids.vat_rate`) : source unique depuis #232, versionnée par
 * valid_from/valid_to, aussi bien pour la décomposition HTVA des montants TTC que
 * pour la TVA du prix spot.
 */
final class CostCalculationService
{
    /** Coefficient PCS gaz par défaut (kWh/m³) en l'absence de valeur configurée. */
    private const DEFAULT_PCS = 10.55;

    /**
     * Quantités électriques réparties entre sous-périodes tarifaires (#2). Clés du
     * contrat de deltas rendu par LegacyDailyRepositoryInterface.
     */
    private const ELECTRICITY_QUANTITY_KEYS = ['prelev_jour', 'prelev_nuit', 'injec_jour', 'injec_nuit', 'solar'];

    /**
     * Part minimale de consommation devant être mesurée au pas de 15 min pour qu'une
     * période soit facturée au quart d'heure (#230). En dessous, l'essentiel du profil
     * intra-horaire serait reconstruit par étalement plutôt que mesuré : mieux vaut le
     * calcul horaire, qui repose sur un prix PT60M publié, qu'un quart-horaire de
     * façade. Le seuil laisse passer les trous ponctuels d'un flux quart-horaire
     * (relevé manqué, coupure) sans faire basculer tout le mois.
     */
    private const QUARTER_READINGS_MIN_PCT = 80.0;

    /**
     * Part minimale de consommation devant disposer d'un prix pour qu'une série de
     * prix soit retenue. En dessous, les créneaux non couverts ne retombent pas sur
     * une autre série de prix mais sur le tarif fournisseur CLASSIQUE : une série
     * lacunaire ferait donc sortir l'essentiel de la période du tarif dynamique,
     * sans que `price_source` le signale. Mieux vaut alors la série concurrente,
     * moins fine mais complète.
     */
    private const PRICE_COVERAGE_MIN_PCT = 80.0;

    private const MONTHLY_PRICES_UNAVAILABLE_KEY = 'dash.warn.monthly_prices_unavailable';

    /**
     * Longueur maximale d'une période à bornes libres (#241).
     *
     * {@see TariffPeriodSplitter::split()} alloue un DateTimeImmutable par jour de
     * la période : une plage saisie de travers (« 1900 → 9999 », un chiffre d'année
     * mal tapé) demanderait des millions d'objets et tuerait le worker sur la
     * mémoire. Dix ans couvrent largement tout cycle de régularisation réel, tout en
     * bornant l'allocation à quelques milliers d'objets.
     */
    public const MAX_PERIOD_DAYS = 3660;

    /**
     * @param bool $dynamicEnabled Kill-switch global du tarif dynamique (config
     *        `dynamic_prices.enabled`). false = tarif dynamique désactivé, toute
     *        grille dynamique est alors calculée comme une grille fixe.
     * @param float $supplierMarkupPerKwh Marge fournisseur €/kWh ajoutée au prix
     *        spot TTC, par utilisateur (user_profiles.supplier_markup_per_kwh).
     *        Sert de REPLI depuis #228 : une grille portant des lignes spot_coefficient
     *        ou spot_offset fait autorité et ce champ est alors ignoré
     *        (cf. SpotFormulaResolver).
     * @param string $tariffTimezone Fuseau (IANA) du contrat. Il borne la bascule
     *        tarifaire jour/nuit (T1/T2) et la frontière entre deux sous-périodes,
     *        qui tombe à minuit chez l'utilisateur (#16). Les clés horaires étant
     *        stockées en UTC (cf. App\Support\Dates), on reconvertit vers ce fuseau
     *        avant de classer une heure ou d'ouvrir une sous-période. Par utilisateur
     *        (user_profiles.timezone) ; défaut UTC, aligné sur `UserProfile::defaults()`
     *        et sur le schéma. Sépare la facturation (fuseau contrat) de l'affichage.
     */
    public function __construct(
        private readonly LegacyDailyRepositoryInterface $legacyRepo,
        private readonly TariffRepositoryInterface $tariffRepo,
        private readonly GasReadingRepositoryInterface $gasRepo,
        private readonly TariffCalculatorService $calculator,
        private readonly MonthlyConsumptionInterpolator $interpolator = new MonthlyConsumptionInterpolator(),
        private readonly ?DynamicPriceRepositoryInterface $dynamicPriceRepo = null,
        private readonly bool $dynamicEnabled = false,
        private readonly ?MeterReadingRepositoryInterface $waterRepo = null,
        private readonly float $supplierMarkupPerKwh = 0.0,
        private readonly string $tariffTimezone = 'UTC',
        private readonly TariffPeriodSplitter $splitter = new TariffPeriodSplitter(),
        private readonly CostBreakdownAggregator $aggregator = new CostBreakdownAggregator(),
        private readonly SpotFormulaResolver $formulaResolver = new SpotFormulaResolver(),
        private readonly MonthlyIndexedPriceCalculator $monthlyCalculator = new MonthlyIndexedPriceCalculator(),
        private readonly ?LoadProfileRepositoryInterface $loadProfileRepo = null,
    ) {
    }

    /**
     * Estimate electricity cost for the current calendar month.
     * Uses delta between first reading of the month and the latest available reading.
     *
     * @return array<string, mixed>
     */
    public function estimateCurrentMonthElectricity(): array
    {
        $deltas = $this->legacyRepo->getMonthlyDeltas();

        if (empty($deltas)) {
            return self::unavailable('No data for current month', 'dash.reason.no_data_month');
        }

        $from = Dates::fromDbString($deltas['from']);
        $to   = Dates::fromDbString($deltas['to']);
        $days = $this->computeDays($from, $to);

        $coverage = $this->coverageFor('electricity', $from, $to, $days);
        if ($coverage->segments === []) {
            return self::unavailable('No active electricity tariff configured', 'dash.reason.no_tariff_electricity');
        }

        return $this->buildMonthlyElectricityResponse($deltas, $coverage, $days);
    }

    /**
     * Estimate electricity cost for any given calendar month (year + month).
     *
     * @return array<string, mixed>
     */
    public function estimateMonthElectricity(int $year, int $month): array
    {
        $deltas = $this->legacyRepo->getMonthlyDeltasForMonth($year, $month);

        if (empty($deltas)) {
            return self::unavailable(sprintf('No data for %04d-%02d', $year, $month), 'dash.reason.no_data_month');
        }

        $from = Dates::fromDbString($deltas['from']);
        $to   = Dates::fromDbString($deltas['to']);
        $days = $this->computeDays($from, $to);

        $coverage = $this->coverageFor('electricity', $from, $to, $days);
        if ($coverage->segments === []) {
            return self::unavailable(
                sprintf('No active electricity tariff for %04d-%02d', $year, $month),
                'dash.reason.no_tariff_electricity',
            );
        }

        return $this->buildMonthlyElectricityResponse($deltas, $coverage, $days);
    }

    /**
     * Coût « tout dynamique » du mois courant : toutes les sous-périodes sont
     * indexées au spot, quel que soit le mode de leur grille.
     *
     * Depuis #245, ce n'est plus le pendant de {@see estimateCurrentMonthElectricity()}
     * — qui applique désormais à chaque sous-période SON propre mode — mais une
     * projection indexée conservant le mode mensuel pour le rapprochement de facture.
     * Le dashboard utilise les méthodes Comparison pour simuler un prix au créneau.
     * `is_simulation` dit si la réponse correspond au contrat en vigueur.
     *
     * @return array<string, mixed>
     */
    public function estimateCurrentMonthElectricityDynamic(): array
    {
        return $this->currentMonthDynamic(false);
    }

    /**
     * Comparatif au prix du créneau, distinct du contrat mensuel.
     * @return array<string, mixed>
     */
    public function estimateCurrentMonthElectricityComparison(): array
    {
        return $this->currentMonthDynamic(true);
    }

    /** @return array<string, mixed> */
    private function currentMonthDynamic(bool $comparison): array
    {
        $deltas = $this->legacyRepo->getMonthlyDeltas();
        if (empty($deltas)) {
            return self::unavailable('No data for current month', 'dash.reason.no_data_month');
        }

        $from = Dates::fromDbString($deltas['from']);
        $to   = Dates::fromDbString($deltas['to']);
        $days = $this->computeDays($from, $to);

        $coverage = $this->coverageFor('electricity', $from, $to, $days);
        if ($coverage->segments === []) {
            return self::unavailable('No active electricity tariff configured', 'dash.reason.no_tariff_electricity');
        }

        return $this->buildDynamicResponse($deltas, $coverage->segments, $days, $comparison);
    }

    /**
     * Pendant de {@see estimateCurrentMonthElectricityDynamic()} pour un mois donné.
     *
     * @return array<string, mixed>
     */
    public function estimateMonthElectricityDynamic(int $year, int $month): array
    {
        return $this->monthDynamic($year, $month, false);
    }

    /**
     * Comparatif historique au prix du créneau.
     * @return array<string, mixed>
     */
    public function estimateMonthElectricityComparison(int $year, int $month): array
    {
        return $this->monthDynamic($year, $month, true);
    }

    /** @return array<string, mixed> */
    private function monthDynamic(int $year, int $month, bool $comparison): array
    {
        $deltas = $this->legacyRepo->getMonthlyDeltasForMonth($year, $month);
        if (empty($deltas)) {
            return self::unavailable(sprintf('No data for %04d-%02d', $year, $month), 'dash.reason.no_data_month');
        }

        $from = Dates::fromDbString($deltas['from']);
        $to   = Dates::fromDbString($deltas['to']);
        $days = $this->computeDays($from, $to);

        $coverage = $this->coverageFor('electricity', $from, $to, $days);
        if ($coverage->segments === []) {
            return self::unavailable(
                sprintf('No active electricity tariff for %04d-%02d', $year, $month),
                'dash.reason.no_tariff_electricity',
            );
        }

        return $this->buildDynamicResponse($deltas, $coverage->segments, $days, $comparison);
    }

    /**
     * Estimation électricité sur une période à dates QUELCONQUES (#241).
     *
     * Même calcul que le mois calendaire, dont les bornes ne sont qu'un cas
     * particulier : un bilan d'acomptes court « du 06/06/2025 au 01/07/2026 » et
     * doit être facturé sur cette fenêtre-là, pas sur les treize mois qu'elle
     * effleure.
     *
     * Chaque sous-période est facturée dans le mode de SA grille (#245) : l'appelant
     * n'a plus à choisir entre les deux calculs, ni à connaître le contrat.
     *
     * @return array<string, mixed>
     */
    public function estimatePeriodElectricity(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->electricityBetween($from, $to);
    }

    /**
     * Corps de l'estimation de période électricité.
     *
     * La fenêtre EFFECTIVE est celle que renvoie le repository, pas celle qui est
     * demandée : la borne de fin est clampée sur le dernier relevé disponible.
     * Une période qui déborde sur le futur est donc facturée jusqu'aux données
     * réelles, sans projection.
     *
     * @return array<string, mixed>
     */
    private function electricityBetween(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $invalid = self::rejectUnusablePeriod($from, $to);
        if ($invalid !== null) {
            return $invalid;
        }

        $deltas = $this->legacyRepo->getDeltasBetween(Dates::toDbString($from), Dates::toDbString($to));
        if (empty($deltas)) {
            return self::unavailable(
                sprintf('No data for %s → %s', $from->format('Y-m-d'), $to->format('Y-m-d')),
                'dash.reason.no_data_month',
            );
        }

        $realFrom = Dates::fromDbString($deltas['from']);
        $realTo   = Dates::fromDbString($deltas['to']);
        $days     = $this->periodDays($realFrom, $realTo);

        $coverage = $this->coverageFor('electricity', $realFrom, $realTo, $days);
        if ($coverage->segments === []) {
            return self::unavailable(
                sprintf('No active electricity tariff for %s → %s', $from->format('Y-m-d'), $to->format('Y-m-d')),
                'dash.reason.no_tariff_electricity',
            );
        }

        $response = self::withTariffMetadata($this->buildElectricityResponse($deltas, $coverage->segments, $days), $coverage);

        // Les bornes de relevés sont clampées sur le relevé le plus proche : un flux
        // arrêté en mars donne un coût qui s'arrête en mars, sans que le montant le
        // dise. L'appelant doit pouvoir distinguer « consommation de la période » de
        // « consommation des données disponibles » (#241).
        $response['coverage_complete'] = $this->coversPeriod(
            is_string($deltas['data_from'] ?? null) ? $deltas['data_from'] : null,
            is_string($deltas['data_to'] ?? null) ? $deltas['data_to'] : null,
            $from,
            $to,
        );

        return $response;
    }

    /**
     * La fenêtre de relevés couvre-t-elle la période demandée ?
     *
     * Tolérance d'un jour à chaque bout : un relevé quotidien tombe rarement pile à
     * la seconde de la borne, et signaler une lacune pour quelques heures rendrait
     * l'avertissement permanent — donc ignoré.
     */
    private function coversPeriod(?string $dataFrom, ?string $dataTo, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        if ($dataFrom === null || $dataTo === null) {
            return false;
        }

        $tolerance = 86400;

        return Dates::fromDbString($dataFrom)->getTimestamp() <= $from->getTimestamp() + $tolerance
            && Dates::fromDbString($dataTo)->getTimestamp() >= $to->getTimestamp() - $tolerance;
    }

    /**
     * Estimate gas cost between the two most recent manual readings.
     * Returns ['available' => false] when fewer than two readings exist.
     *
     * @return array<string, mixed>
     */
    public function estimateLastGasPeriod(): array
    {
        $pair = $this->gasRepo->getLastTwoReadings();

        if ($pair['from'] === null || $pair['to'] === null) {
            return self::unavailable('Il faut au moins deux relevés gaz.', 'dash.reason.gas_two_readings');
        }

        // Horodatages relus en UTC, comme toute date venant de la base (#16) :
        // cohérent avec les autres calculs de période de ce service (élec/eau) et
        // indépendant du fuseau PHP par défaut, réglé par machine via config.php.
        $from = Dates::fromDbString($pair['from']['reading_at']);
        $to   = Dates::fromDbString($pair['to']['reading_at']);
        $days = max(1, (int) $from->setTime(0, 0, 0)->diff($to->setTime(0, 0, 0))->days);

        $coverage = $this->coverageFor('gas', $from, $to, $days);
        $segments = $coverage->segments;
        if ($segments === []) {
            return self::unavailable('Aucun tarif gaz configuré pour cette période.', 'dash.reason.no_tariff_gas');
        }

        $deltaM3 = max(0.0, (float) $pair['to']['counter_m3'] - (float) $pair['from']['counter_m3']);
        $gas     = $this->buildGasCost($segments, $deltaM3, $days, $from);

        return self::withTariffMetadata([
            'available'       => true,
            'period_from'     => $pair['from']['reading_at'],
            'period_to'       => $pair['to']['reading_at'],
            'days'            => $days,
            'delta_m3'        => round($deltaM3, 3),
            'kwh'             => $gas['kwh'],
            'pcs_coefficient' => $gas['pcs'],
            'tariff_name'     => $this->tariffName($segments),
            'currency'        => $segments[0]->grid->currency,
            'tariff_rates'    => $this->dominantGrid($segments)->toTariffArray(),
            'tariff_segments' => $gas['segments'],
            'cost'            => $gas['cost'],
        ], $coverage);
    }

    /**
     * Estimate gas cost for any given calendar month using LINEAR INTERPOLATION
     * TO MIDNIGHT (cf. MonthlyConsumptionInterpolator).
     *
     * On estime l'index théorique à minuit le 1er de M et le 1er de M+1 à partir
     * de la fenêtre de relevés (le dernier avant le mois, ceux du mois, le premier
     * après le mois). Les relevés intermédiaires servent d'ancrages et le décalage
     * horaire des relevés manuels (relevé à 07:54 → minuit) est récupéré par
     * extrapolation aux bornes. Mois en cours → projection jusqu'à fin de mois.
     *
     * @return array<string, mixed>
     */
    public function estimateMonthGas(int $year, int $month): array
    {
        $series = $this->toSeries($this->gasRepo->getReadingsForInterpolation($year, $month));
        $interp = $this->interpolator->interpolateMonth($series, $year, $month);

        return $this->gasResponse($interp, sprintf('%04d-%02d', $year, $month), $series);
    }

    /**
     * Estimation gaz sur une période à dates QUELCONQUES (#241) — même moteur
     * d'interpolation, bornes libres.
     *
     * @return array<string, mixed>
     */
    public function estimatePeriodGas(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $invalid = self::rejectUnusablePeriod($from, $to);
        if ($invalid !== null) {
            return $invalid;
        }

        $series = $this->toSeries($this->gasRepo->getReadingsForRange(Dates::toDbString($from), Dates::toDbString($to)));
        $interp = $this->interpolator->interpolateRange($series, $from, $to);

        $response = $this->gasResponse($interp, $from->format('Y-m-d') . ' → ' . $to->format('Y-m-d'), $series);
        $response['coverage_complete'] = self::boundsAreMeasured($interp);

        return $response;
    }

    /**
     * Habille un résultat d'interpolation gaz d'un coût tarifaire.
     *
     * Corps commun au mois calendaire et à la période libre : seule la façon
     * d'obtenir les deux bornes les distingue.
     *
     * @param string                          $label  Période, telle qu'affichée dans le message d'indisponibilité.
     * @param list<array{ts:int,value:float}> $series Relevés ayant servi à l'interpolation, pour
     *                                                répartir le volume entre sous-périodes (#255).
     * @return array<string, mixed>
     */
    private function gasResponse(MonthInterpolation $interp, string $label, array $series): array
    {
        if (!$interp->available) {
            return ['available' => false, 'reason' => $interp->reason, 'reason_key' => $interp->reasonKey];
        }

        $startDt = Dates::fromDbString($interp->monthStart);

        // ── Tariff & PCS ──────────────────────────────────────────────────────
        $coverage = $this->coverageFor('gas', $startDt, Dates::fromDbString($interp->monthEnd), $interp->days);
        $segments = $coverage->segments;
        if ($segments === []) {
            return self::unavailable(
                sprintf('Aucun tarif gaz configuré pour %s.', $label),
                'dash.reason.no_tariff_gas',
            );
        }

        $gas = $this->buildGasCost(
            $segments,
            $interp->monthlyDelta,
            $interp->days,
            $startDt,
            $series,
            $interp->startTs,
            $interp->endTs,
        );

        return self::withTariffMetadata([
            'available'       => true,
            // Fenêtre calendaire effective (bornes interpolées à minuit).
            'period_from'     => $interp->monthStart,
            'period_to'       => $interp->monthEnd,
            'month_start'     => $interp->monthStart,
            'month_end'       => $interp->monthEnd,
            'days'            => $interp->days,
            'calendar_days'   => $interp->calendarDays,
            'is_projection'   => $interp->isProjection,
            'delta_m3'        => round($interp->monthlyDelta, 3),
            'kwh'             => round($gas['kwh'], 2),
            'pcs_coefficient' => $gas['pcs'],
            'tariff_name'     => $this->tariffName($segments),
            'currency'        => $segments[0]->grid->currency,
            'tariff_rates'    => $this->dominantGrid($segments)->toTariffArray(),
            'tariff_segments' => $gas['segments'],
            'cost'            => $gas['cost'],
        ], $coverage);
    }

    /**
     * Volume gaz (m³) entre deux instants QUELCONQUES, SANS exiger de grille
     * tarifaire.
     *
     * {@see estimateMonthGas()} renvoie `available => false` quand aucun tarif gaz
     * n'est configuré ; la card « Gaz » du dashboard n'a besoin que du volume. On
     * isole donc ici l'interpolation, sans résolution tarifaire — symétrique du
     * volet « volume seul » de {@see estimateMonthWater()}.
     *
     * Les bornes sont libres, et non celles d'un mois calendaire : les cards
     * comparent le mois en cours à la MÊME fenêtre du mois précédent (#5).
     *
     * @return array<string, mixed>
     */
    public function periodGasVolume(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $invalid = self::rejectUnusablePeriod($from, $to);
        if ($invalid !== null) {
            return $invalid;
        }

        $series = $this->toSeries($this->gasRepo->getReadingsForRange(Dates::toDbString($from), Dates::toDbString($to)));

        return self::volumeResponse($this->interpolator->interpolateRange($series, $from, $to));
    }

    /**
     * Volume eau (m³) entre deux instants QUELCONQUES, sans grille tarifaire (#5).
     * Symétrique de {@see periodGasVolume()} ; le repository eau reste optionnel.
     *
     * @return array<string, mixed>
     */
    public function periodWaterVolume(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($this->waterRepo === null) {
            return self::unavailable('Relevés eau indisponibles.', 'dash.reason.water_no_readings');
        }

        $invalid = self::rejectUnusablePeriod($from, $to);
        if ($invalid !== null) {
            return $invalid;
        }

        $series = $this->toSeries($this->waterRepo->getReadingsForRange(Dates::toDbString($from), Dates::toDbString($to)));

        return self::volumeResponse($this->interpolator->interpolateRange($series, $from, $to));
    }

    /**
     * Volume seul (sans coût) d'un résultat d'interpolation gaz/eau : corps commun
     * au mois calendaire et à la période libre.
     *
     * @return array<string, mixed>
     */
    private static function volumeResponse(MonthInterpolation $interp): array
    {
        if (!$interp->available) {
            return ['available' => false, 'reason' => $interp->reason, 'reason_key' => $interp->reasonKey];
        }

        return [
            'available'     => true,
            'period_from'   => $interp->monthStart,
            'period_to'     => $interp->monthEnd,
            'days'          => $interp->days,
            'calendar_days' => $interp->calendarDays,
            'is_projection' => $interp->isProjection,
            'delta_m3'      => round($interp->monthlyDelta, 3),
        ];
    }

    /**
     * Estimate water cost/consumption for a calendar month, using the same
     * midnight interpolation as gas. Si une grille tarifaire « eau » est active,
     * on ajoute le coût (cost / tariff_name / currency) ; sinon on renvoie le
     * volume seul (rétrocompat : l'eau n'avait pas de tarif auparavant).
     *
     * @return array<string, mixed>
     */
    public function estimateMonthWater(int $year, int $month): array
    {
        if ($this->waterRepo === null) {
            return self::unavailable('Relevés eau indisponibles.', 'dash.reason.water_no_readings');
        }

        $series = $this->toSeries($this->waterRepo->getReadingsForInterpolation($year, $month));

        return $this->waterResponse($this->interpolator->interpolateMonth($series, $year, $month), $series);
    }

    /**
     * Estimation eau sur une période à dates QUELCONQUES (#241) — même moteur
     * d'interpolation que le gaz, bornes libres.
     *
     * @return array<string, mixed>
     */
    public function estimatePeriodWater(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($this->waterRepo === null) {
            return self::unavailable('Relevés eau indisponibles.', 'dash.reason.water_no_readings');
        }

        $invalid = self::rejectUnusablePeriod($from, $to);
        if ($invalid !== null) {
            return $invalid;
        }

        $series = $this->toSeries($this->waterRepo->getReadingsForRange(Dates::toDbString($from), Dates::toDbString($to)));
        $interp = $this->interpolator->interpolateRange($series, $from, $to);

        $response = $this->waterResponse($interp, $series);
        $response['coverage_complete'] = self::boundsAreMeasured($interp);

        return $response;
    }

    /**
     * Refuse une période inexploitable, AVANT tout accès aux données : bornes
     * inversées, ou plage si longue que le découpage tarifaire épuiserait la
     * mémoire ({@see self::MAX_PERIOD_DAYS}). Renvoie null quand la période est
     * acceptable.
     *
     * La garde vit ici plutôt que dans l'appelant : c'est ce service qui commande
     * le splitter, donc lui qui doit protéger le worker — quel que soit le chemin
     * par lequel la période arrive.
     *
     * @return array<string, mixed>|null
     */
    private static function rejectUnusablePeriod(DateTimeImmutable $from, DateTimeImmutable $to): ?array
    {
        if ($to <= $from) {
            return self::unavailable('Période invalide : la fin doit suivre le début.', 'dash.reason.invalid_period');
        }

        $days = ($to->getTimestamp() - $from->getTimestamp()) / 86400;
        if ($days > self::MAX_PERIOD_DAYS) {
            return self::unavailable(
                sprintf('Période trop longue : %d jours au maximum.', self::MAX_PERIOD_DAYS),
                'dash.reason.period_too_long',
            );
        }

        return null;
    }

    /**
     * Les deux bornes de l'interpolation reposent-elles sur des relevés réels ?
     *
     * `extrapolated` signale une borne HORS de la plage des relevés : la valeur est
     * alors obtenue en prolongeant la pente du segment de bord — une projection, pas
     * une mesure. Sur un mois en cours c'est le comportement voulu ; sur un bilan
     * d'acomptes, présenter une consommation projetée comme consommée fausserait le
     * solde sans le dire (#241).
     */
    private static function boundsAreMeasured(MonthInterpolation $interp): bool
    {
        return $interp->available
            && $interp->startKind !== 'extrapolated'
            && $interp->endKind !== 'extrapolated';
    }

    /**
     * Habille un résultat d'interpolation eau : volume seul, plus le coût si une
     * grille « eau » couvre la période. Corps commun au mois et à la période libre.
     *
     * @param  list<array{ts:int,value:float}> $series Relevés ayant servi à l'interpolation (#255).
     * @return array<string, mixed>
     */
    private function waterResponse(MonthInterpolation $interp, array $series): array
    {
        if (!$interp->available) {
            return ['available' => false, 'reason' => $interp->reason, 'reason_key' => $interp->reasonKey];
        }

        $result = [
            'available'     => true,
            'period_from'   => $interp->monthStart,
            'period_to'     => $interp->monthEnd,
            'month_start'   => $interp->monthStart,
            'month_end'     => $interp->monthEnd,
            'days'          => $interp->days,
            'calendar_days' => $interp->calendarDays,
            'is_projection' => $interp->isProjection,
            'delta_m3'      => round($interp->monthlyDelta, 3),
        ];

        $startDt  = Dates::fromDbString($interp->monthStart);
        $coverage = $this->coverageFor('water', $startDt, Dates::fromDbString($interp->monthEnd), $interp->days);
        $segments = $coverage->segments;

        if ($segments !== []) {
            $breakdowns = [];
            $volumes    = $this->volumesPerSegment(
                $segments,
                $interp->days,
                $interp->monthlyDelta,
                $interp->startTs,
                $interp->endTs,
                $series,
            );

            foreach ($segments as $i => $segment) {
                $breakdowns[] = $this->calculator->calculateWaterCost(
                    $volumes[$i],
                    $segment->days,
                    $segment->grid->toCalculationTariff(),
                    $this->monthsOverride($segments, $interp->days, $segment),
                );
            }

            $result['tariff_name']     = $this->tariffName($segments);
            $result['currency']        = $segments[0]->grid->currency;
            $result['tariff_rates']    = $this->dominantGrid($segments)->toTariffArray();
            $result['tariff_segments'] = $this->segmentsMeta($segments, $breakdowns);
            $result['cost']            = $this->aggregator->aggregate($breakdowns);
        }

        // Sans grille eau, la réponse reste `available` avec le volume seul
        // (rétrocompat) : `tariff_gap` est alors le seul signal disant pourquoi il
        // n'y a pas de montant.
        return self::withTariffMetadata($result, $coverage);
    }

    // ── Helpers privés ─────────────────────────────────────────────────────────

    /**
     * Convertit une fenêtre de relevés compteur (reading_at + counter_m3) en série
     * {ts, value} consommée par MonthlyConsumptionInterpolator.
     *
     * @param list<array{reading_at: string, counter_m3: float}> $readings
     * @return list<array{ts: int, value: float}>
     */
    private function toSeries(array $readings): array
    {
        return array_map(
            static fn (array $r): array => [
                // reading_at est stocké en UTC : instant absolu déterministe.
                'ts'    => (new DateTimeImmutable($r['reading_at'], new DateTimeZone('UTC')))->getTimestamp(),
                'value' => (float) $r['counter_m3'],
            ],
            $readings,
        );
    }

    /**
     * Calcule le nombre de jours pour une période électricité.
     *
     * Convention `[from, to)` (bornes ouvertes à droite, sans +1), identique à
     * celle du gaz ({@see estimateLastGasPeriod()}) : on compte les jours pleins
     * écoulés entre minuit de $from et minuit de $to. Ainsi une période
     * 1er→13 juillet 08:00 vaut 12 jours (et non 13), et une période intra-journée
     * vaut 1 jour (minimum). Uniformise la proratisation des postes fixes entre
     * fluides (#130 B1).
     *
     * Si les horodatages chevauchent deux mois (from en fin de mois N, to en mois N+1) :
     * on utilise le nombre total de jours du mois de $from.
     */
    private function computeDays(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        if ($from->format('Y-m') === $to->format('Y-m')) {
            return max(1, (int) $from->setTime(0, 0, 0)->diff($to->setTime(0, 0, 0))->days);
        }

        return (int) $from->format('t');
    }

    /**
     * Nombre de jours d'une période à bornes libres (#241).
     *
     * Distinct de {@see computeDays()}, qui répond « nombre de jours du mois de
     * $from » dès que la période chevauche deux mois — hypothèse juste pour un
     * mois calendaire, fausse pour une période de treize mois, dont les forfaits
     * (abonnement mensuel, redevance annuelle) seraient alors proratisés sur un
     * seul mois.
     */
    private function periodDays(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return max(1, (int) round(($to->getTimestamp() - $from->getTimestamp()) / 86400));
    }

    // ── Sous-périodes tarifaires (#196) ───────────────────────────────────────

    /**
     * Découpe une période en sous-périodes tarifaires homogènes : une par grille
     * successivement active. Renvoie [] si aucune grille ne couvre la période —
     * les appelants transforment ce cas en réponse `available => false`.
     *
     * La fenêtre balayée par le découpage est celle des $days jours à partir de
     * $from (computeDays() peut renvoyer le nombre de jours du mois quand la
     * période chevauche deux mois) ; la fenêtre INTERROGÉE va jusqu'à $to, qui
     * peut être postérieur.
     *
     * Repli : si aucune grille n'est active pendant la fenêtre balayée mais qu'une
     * l'est à la borne de fin, elle couvre toute la période — c'est le comportement
     * de l'ancien `findActiveGrid($from) ?? findActiveGrid($to)`, qui rendait un
     * coût dès la création d'une grille démarrant aujourd'hui. La couverture rendue
     * porte alors `missingDays === $days` : le montant existe, mais aucun de ses
     * jours n'est réellement tarifé (#6).
     */
    private function coverageFor(string $energyType, DateTimeImmutable $from, DateTimeImmutable $to, int $days): TariffCoverage
    {
        $start   = $from->setTime(0, 0, 0);
        $scanEnd = $start->modify(sprintf('+%d day', max(0, $days - 1)));

        $grids    = $this->tariffRepo->findActiveGridsBetween($energyType, $start, max($scanEnd, $to->setTime(0, 0, 0)));
        $coverage = $this->splitter->analyse($grids, $start, $days);

        if ($coverage->segments === [] && $grids !== []) {
            return new TariffCoverage(
                [new TariffSegment($grids[0], $start, $scanEnd, $days)],
                $days,
                $days,
                $start,
                $scanEnd,
            );
        }

        return $coverage;
    }

    /**
     * Réponse « rien à montrer », avec son motif sous deux formes : `reason`, texte
     * technique conservé pour l'API et les logs, et `reason_key`, la clé de
     * catalogue que l'UI traduit dans la langue de l'utilisateur (#6). Le service
     * n'a pas de Translator — c'est le client qui rend, à partir du sous-catalogue
     * `dash.*` déjà exporté par le template.
     *
     * @return array{available: false, reason: string, reason_key: string}
     */
    private static function unavailable(string $reason, string $reasonKey): array
    {
        return ['available' => false, 'reason' => $reason, 'reason_key' => $reasonKey];
    }

    /**
     * Signale les trous de couverture et les devises incompatibles. Les clés
     * n'apparaissent que lorsqu'un de ces diagnostics s'applique.
     *
     * @param  array<string, mixed> $response
     * @return array<string, mixed>
     */
    private static function withTariffMetadata(array $response, TariffCoverage $coverage): array
    {
        $gap = $coverage->toGapArray();
        if ($gap !== null) {
            $response['tariff_gap'] = $gap;
        }

        $currencies = array_map(static fn (TariffSegment $segment): string => $segment->grid->currency, $coverage->segments);
        if (count(array_unique($currencies)) > 1) {
            $response['mixed_currencies'] = true;
        }

        return $response;
    }

    /**
     * Nombre de mois facturés attribué à une sous-période : les mois de la période
     * ENTIÈRE, répartis au prorata des jours. null en mono-grille → le calculateur
     * garde son plancher entier historique (aucun changement de comportement).
     *
     * @param list<TariffSegment> $segments
     */
    private function monthsOverride(array $segments, int $totalDays, TariffSegment $segment): ?float
    {
        if (count($segments) < 2) {
            return null;
        }

        return $this->calculator->wholeMonths($totalDays) * $segment->fraction($totalDays);
    }

    /**
     * Volume attribué à chaque sous-période tarifaire, interpolé sur SES PROPRES
     * bornes plutôt que réparti au prorata des jours (#255).
     *
     * Le prorata au jour suppose une consommation uniforme. C'est faux pour le gaz,
     * fortement saisonnier : sur janvier→juin, une grille qui démarre au 1er avril
     * recevait la moitié du volume alors que la moitié hivernale en concentre les
     * trois quarts. La somme mensuelle du dashboard ne souffrait pas de ce biais
     * (chaque mois porte son propre volume interpolé), d'où l'écart constaté avec
     * la page advances sur une même fenêtre.
     *
     * Les deltas bruts télescopent vers `indexEnd - indexStart` NON arrondi, alors
     * que `$totalDelta` l'est à 3 décimales : la renormalisation finale absorbe cet
     * écart au lieu de le propager, ce qui préserve `delta_m3`, le PCS effectif et
     * l'égalité `Σ tariff_segments[*].total ≈ cost.total`.
     *
     * @param  list<TariffSegment>             $segments
     * @param  list<array{ts:int,value:float}> $series
     * @return list<float> Volumes par segment, de somme exactement $totalDelta.
     */
    private function volumesPerSegment(
        array $segments,
        int $totalDays,
        float $totalDelta,
        int $startTs,
        int $endTs,
        array $series,
    ): array {
        if (count($segments) < 2) {
            return [$totalDelta];
        }

        // Les deux voies (mois calendaire et période libre) produisent des minuits
        // UTC, et un jour UTC vaut toujours 86400 s : aucun piège d'heure d'été.
        $raw    = [];
        $offset = 0;
        foreach ($segments as $segment) {
            $a       = $startTs + $offset * 86400;
            $offset += $segment->days;
            $b       = min($startTs + $offset * 86400, $endTs);

            $indexA = $this->interpolator->interpolateValueAt($series, $a);
            $indexB = $this->interpolator->interpolateValueAt($series, $b);

            if ($indexA === null || $indexB === null) {
                return $this->dayProrataVolumes($segments, $totalDays, $totalDelta);
            }

            $raw[] = max(0.0, $indexB - $indexA);
        }

        // Série dégénérée (compteur remis à zéro, relevés insuffisants) : on garde
        // l'ancien comportement plutôt que de rendre des volumes tous nuls.
        $sum = array_sum($raw);
        if ($sum <= 0.0) {
            return $this->dayProrataVolumes($segments, $totalDays, $totalDelta);
        }

        return array_map(static fn (float $v): float => $totalDelta * $v / $sum, $raw);
    }

    /**
     * Répartition historique du volume : au prorata des jours de chaque sous-période.
     * Sert de repli quand les relevés ne permettent pas d'interpoler (#255).
     *
     * @param  list<TariffSegment> $segments
     * @return list<float>
     */
    private function dayProrataVolumes(array $segments, int $totalDays, float $totalDelta): array
    {
        return array_map(
            static fn (TariffSegment $s): float => $totalDelta * $s->fraction($totalDays),
            $segments,
        );
    }

    /**
     * Quantités électriques attribuées à chaque sous-période tarifaire, mesurées sur
     * SES PROPRES bornes plutôt que réparties au prorata des jours (#2). Pendant
     * électricité de {@see volumesPerSegment()}, qui corrige le même défaut pour le
     * gaz et l'eau (#255).
     *
     * Le prorata au jour suppose une consommation uniforme : faux dès qu'il y a du
     * chauffage électrique, une production solaire saisonnière ou un simple
     * changement de rythme de vie. La somme mensuelle du dashboard ne souffre pas de
     * ce biais — chaque mois porte son propre delta interpolé — d'où l'écart avec une
     * période libre couvrant la même fenêtre.
     *
     * Chaque registre est réparti selon SA propre distribution : le solaire se
     * concentre en été là où le prélèvement de nuit se concentre en hiver, et une
     * clé unique de répartition les fausserait tous les deux.
     *
     * Les deltas rendus par le repository télescopent vers un total non arrondi, et
     * leurs bornes sont clampées sur les relevés réellement présents ; on ne s'en
     * sert donc que comme POIDS, renormalisés sur le total déjà connu. La somme des
     * sous-périodes reste ainsi exactement égale aux `$deltas` de la période, ce qui
     * préserve `Σ tariff_segments[*].total ≈ cost.total` et laisse intactes la
     * réconciliation de facture et la répartition des abonnements — celle-ci
     * continuant de s'appuyer sur les `days` du splitter.
     *
     * @param  array<string, mixed> $deltas
     * @param  list<TariffSegment>  $segments
     * @return list<array<string, float>> Une entrée par sous-période.
     */
    private function quantitiesPerSegment(array $deltas, array $segments, int $days): array
    {
        $totals = [];
        foreach (self::ELECTRICITY_QUANTITY_KEYS as $key) {
            $totals[$key] = (float) ($deltas[$key] ?? 0.0);
        }

        // Mono-grille : rien à répartir, et surtout aucune requête à payer — c'est le
        // cas de l'écrasante majorité des affichages du dashboard. Sans bornes de
        // période exploitables, il n'y a pas non plus de découpe possible.
        if (count($segments) < 2 || !is_string($deltas['from'] ?? null) || !is_string($deltas['to'] ?? null)) {
            return $this->dayProrataQuantities($segments, $days, $totals);
        }

        $raw = $this->legacyRepo->getDeltasByBoundaries($this->segmentBoundaries($deltas['from'], $deltas['to'], $segments));
        if (count($raw) !== count($segments)) {
            return $this->dayProrataQuantities($segments, $days, $totals);
        }

        $quantities = array_fill(0, count($segments), []);
        foreach (self::ELECTRICITY_QUANTITY_KEYS as $key) {
            $sum = 0.0;
            foreach ($raw as $row) {
                $sum += $row[$key];
            }

            // Registre vide, compteur remis à zéro, série plate : rien ne permet de
            // départager les sous-périodes SUR CETTE CLÉ. Le repli est donc par clé —
            // un registre solaire absent ne doit pas renvoyer le prélèvement au prorata.
            if ($sum <= 0.0) {
                foreach ($segments as $i => $segment) {
                    $quantities[$i][$key] = $totals[$key] * $segment->fraction($days);
                }
                continue;
            }

            foreach ($raw as $i => $row) {
                $quantities[$i][$key] = $totals[$key] * $row[$key] / $sum;
            }
        }

        return $quantities;
    }

    /**
     * Bornes des sous-périodes, en instants de base : début réel de la période, puis
     * l'instant qui ouvre chaque sous-période suivante, puis fin réelle.
     *
     * Cet instant est **minuit dans le fuseau du contrat** ({@see $tariffTimezone}),
     * exprimé en UTC — le 1er avril d'un contrat belge ouvre le 31 mars à 22:00 UTC.
     * `$segment->from` descend de `TariffGrid::$validFrom`, une date de validité sans
     * heure : c'est bien un jour civil du contrat, pas un instant absolu. Découper à
     * minuit UTC (#16) rattachait 1 à 2 h de kWh à une sous-période pendant que leur
     * coût indexé était compté dans l'autre par {@see segmentIndexForHour()}, qui
     * classe les créneaux au jour civil du contrat depuis #232. Les deux coupent
     * désormais au même instant.
     *
     * Les bornes intermédiaires sont clampées dans `[from, to]` et forcées
     * croissantes : {@see computeDays()} rend le nombre de jours du MOIS de `$from`
     * quand la période chevauche deux mois, si bien que le découpage peut déborder la
     * fenêtre réellement couverte par les relevés. Un intervalle écrasé rend alors un
     * delta nul, que la renormalisation absorbe — même parade que le
     * `min($startTs + $offset * 86400, $endTs)` du gaz dans {@see volumesPerSegment()}.
     *
     * @param  string              $from Début réel de la période, format DB (UTC).
     * @param  string              $to   Fin réelle, même format.
     * @param  list<TariffSegment> $segments
     * @return list<string>
     */
    private function segmentBoundaries(string $from, string $to, array $segments): array
    {
        $boundaries = [$from];
        foreach (array_slice($segments, 1) as $segment) {
            $at           = Dates::toDbString(Dates::startOfDayIn($segment->from->format('Y-m-d'), $this->tariffTimezone));
            $boundaries[] = max($boundaries[count($boundaries) - 1], min($at, $to));
        }
        $boundaries[] = max($boundaries[count($boundaries) - 1], $to);

        return $boundaries;
    }

    /**
     * Répartition historique des quantités électriques : au prorata des jours de
     * chaque sous-période. Sert de repli quand les relevés ne permettent pas de
     * mesurer la consommation sous-période par sous-période (#2).
     *
     * @param  list<TariffSegment>  $segments
     * @param  array<string, float> $totals
     * @return list<array<string, float>>
     */
    private function dayProrataQuantities(array $segments, int $totalDays, array $totals): array
    {
        return array_map(
            static fn (TariffSegment $s): array => array_map(
                static fn (float $total): float => $total * $s->fraction($totalDays),
                $totals,
            ),
            $segments,
        );
    }

    /**
     * Coût gaz d'une période découpée en sous-périodes : chaque sous-période porte
     * le volume réellement consommé sur ses bornes (#255) et applique le PCS de SA
     * grille (repli sur le dernier PCS connu puis sur la constante par défaut).
     *
     * Sans `$series` (voie « deux derniers relevés », qui part d'index bruts à des
     * heures quelconques et non de bornes interpolées), on garde la répartition au
     * prorata des jours.
     *
     * @param  list<TariffSegment>                  $segments
     * @param  list<array{ts:int,value:float}>|null $series
     * @return array{kwh: float, pcs: float, cost: array<string, mixed>, segments: list<array<string, mixed>>}
     */
    private function buildGasCost(
        array $segments,
        float $deltaM3,
        int $days,
        DateTimeImmutable $from,
        ?array $series = null,
        ?int $startTs = null,
        ?int $endTs = null,
    ): array {
        $breakdowns = [];
        $totalKwh   = 0.0;

        $volumes = ($series !== null && $startTs !== null && $endTs !== null)
            ? $this->volumesPerSegment($segments, $days, $deltaM3, $startTs, $endTs, $series)
            : $this->dayProrataVolumes($segments, $days, $deltaM3);

        foreach ($segments as $i => $segment) {
            $pcs = $segment->grid->pcsCoefficient
                ?? $this->tariffRepo->findMostRecentPcs('gas', $segment->from)
                ?? self::DEFAULT_PCS;

            $kWh       = $this->calculator->m3ToKwh($volumes[$i], $pcs);
            $totalKwh += $kWh;

            $breakdowns[] = $this->calculator->calculateGasCost(
                $kWh,
                $segment->days,
                $segment->grid->toCalculationTariff(),
                $this->monthsOverride($segments, $days, $segment),
            );
        }

        // PCS exposé : celui de la grille tant qu'il n'y en a qu'une, sinon le PCS
        // EFFECTIF de la période (kWh obtenus / m³ consommés). Le dashboard affiche
        // « delta_m3 → kWh » et « PCS x kWh/m³ » côte à côte : avec deux grilles de
        // PCS différents, seul le coefficient effectif redonne le kWh affiché.
        if (count($segments) > 1 && $deltaM3 > 0.0) {
            $pcs = round($totalKwh / $deltaM3, 3);
        } else {
            $pcs = $this->dominantGrid($segments)->pcsCoefficient
                ?? $this->tariffRepo->findMostRecentPcs('gas', $from)
                ?? self::DEFAULT_PCS;
        }

        return [
            'kwh'      => $totalKwh,
            'pcs'      => $pcs,
            'cost'     => $this->aggregator->aggregate($breakdowns),
            'segments' => $this->segmentsMeta($segments, $breakdowns),
        ];
    }

    /**
     * Libellé tarifaire de la période : le nom de la grille, ou les noms des
     * grilles successives joints par « + » quand la période en compte plusieurs.
     *
     * @param list<TariffSegment> $segments
     */
    private function tariffName(array $segments): string
    {
        $names = [];
        foreach ($segments as $segment) {
            $names[$segment->grid->name] = true;
        }

        return implode(' + ', array_keys($names));
    }

    /**
     * Grille de la sous-période la plus longue : sert aux champs qui ne peuvent
     * porter qu'une grille (`tariff_rates`, exploité par TariffController::mapGrid
     * et le repli horaire du tarif dynamique).
     *
     * @param list<TariffSegment> $segments
     */
    private function dominantGrid(array $segments): TariffGrid
    {
        return $segments[$this->dominantIndex($segments)]->grid;
    }

    /**
     * Index de la sous-période la plus longue. Extrait de {@see dominantGrid()} pour que
     * la formule dynamique exposée (#228) désigne la même sous-période que `tariff_rates`.
     *
     * @param list<TariffSegment> $segments
     * @param list<int>|null $among Restreint le choix à ces sous-périodes (#245) : la
     *        formule d'indexation ne doit désigner qu'une grille dynamique. Une liste
     *        vide se comporte comme null — il faut bien renvoyer un index valide.
     */
    private function dominantIndex(array $segments, ?array $among = null): int
    {
        $candidates = ($among === null || $among === []) ? array_keys($segments) : $among;

        $best = $candidates[0];
        foreach ($candidates as $i) {
            if ($segments[$i]->days > $segments[$best]->days) {
                $best = $i;
            }
        }

        return $best;
    }

    /**
     * Détail par sous-période exposé au dashboard (affiché seulement quand la
     * période en compte plusieurs).
     *
     * @param  list<TariffSegment> $segments
     * @param  list<array<string, mixed>> $breakdowns
     * @return list<array<string, mixed>>
     */
    private function segmentsMeta(array $segments, array $breakdowns): array
    {
        $meta = [];
        foreach ($segments as $i => $segment) {
            $meta[] = [
                'name'     => $segment->grid->name,
                'from'     => $segment->from->format('Y-m-d'),
                'to'       => $segment->to->format('Y-m-d'),
                'days'     => $segment->days,
                'currency' => $segment->grid->currency,
                'total'    => (float) ($breakdowns[$i]['total'] ?? 0.0),
            ];
        }

        return $meta;
    }

    /**
     * Sous-période à laquelle rattacher une clé de créneau (heure ou quart d'heure,
     * stockée en UTC) : on la classe par sa date dans le fuseau du contrat, comme la
     * bascule jour/nuit. Les créneaux hors fenêtre sont rattachés au segment le plus
     * proche.
     *
     * @param list<TariffSegment> $segments
     */
    private function segmentIndexForHour(array $segments, string $hour): int
    {
        $day = (new DateTimeImmutable($hour, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->tariffTimezone))
            ->format('Y-m-d');

        foreach ($segments as $i => $segment) {
            if ($day <= $segment->to->format('Y-m-d')) {
                return $i;
            }
        }

        return count($segments) - 1;
    }

    /**
     * @param array<string, mixed> $deltas
     * @return array<string, mixed>
     */
    private function buildMonthlyElectricityResponse(array $deltas, TariffCoverage $coverage, int $days): array
    {
        $response = self::withTariffMetadata($this->buildElectricityResponse($deltas, $coverage->segments, $days), $coverage);
        /** @var array{lines: list<array{kind: string}>, register_costs: array{import_t1: float, import_t2: float, other: float}} $cost */
        $cost = $response['cost'];
        $offPeakKinds = [ComponentKind::EnergyT2->value, ComponentKind::PerKwhT2->value];
        if (array_intersect($offPeakKinds, array_column($cost['lines'], 'kind')) === []) {
            return $response;
        }

        $kwhT1 = (float) ($deltas['prelev_jour'] ?? 0.0);
        $kwhT2 = (float) ($deltas['prelev_nuit'] ?? 0.0);
        $totalKwh = $kwhT1 + $kwhT2;
        $amounts = $cost['register_costs'];
        // Répartir les frais fixes du mois sur tous ses kWh, même si une
        // sous-période a facturé un abonnement sans prélèvement.
        $fixedPerKwh = $totalKwh > 0.0 ? $amounts['other'] / $totalKwh : 0.0;
        $response['cost'] = $cost + ['net_cost_per_kwh_by_register' => [
            't1' => $kwhT1 > 0.0 ? round($amounts['import_t1'] / $kwhT1 + $fixedPerKwh, 6) : null,
            't2' => $kwhT2 > 0.0 ? round($amounts['import_t2'] / $kwhT2 + $fixedPerKwh, 6) : null,
        ]];

        return $response;
    }

    /**
     * Résultat électricité de la période : chaque sous-période est facturée dans le
     * mode de SA grille (#245).
     *
     * Un mois à cheval sur une bascule de contrat additionne donc les deux régimes —
     * les jours sous grille fixe au tarif fournisseur, les jours sous grille dynamique
     * au prix de marché — au lieu de reclasser toute la période dans un mode unique.
     * Sans aucune grille dynamique sur la période, le résultat est celui du calcul
     * classique historique, aux métadonnées de mode près.
     *
     * @param array<string, mixed> $deltas
     * @param list<TariffSegment> $segments
     * @return array<string, mixed>
     */
    private function buildElectricityResponse(array $deltas, array $segments, int $days): array
    {
        return $this->buildResponse(
            $deltas,
            $segments,
            $days,
            $this->dynamicSegmentIndexes($segments),
            $this->quantitiesPerSegment($deltas, $segments, $days),
        );
    }

    /**
     * Projection « tout dynamique » : toutes les sous-périodes sont indexées au spot,
     * y compris celles dont la grille est fixe.
     *
     * Alimente le rapprochement de facture et, avec $comparison, le dashboard, pas la
     * facturation elle-même — celle-ci passe par {@see buildElectricityResponse()}.
     * `is_simulation` distingue les deux cas pour l'UI : à `true`, le montant ne
     * correspond à aucun contrat réellement en vigueur sur la période.
     *
     * Contrairement à la voie hybride, l'indisponibilité des prix est ici une réponse
     * légitime (`available: false`) : une projection dynamique sans prix de marché n'a
     * rien à montrer, là où la facturation, elle, doit toujours rendre un montant.
     *
     * @param array<string, mixed> $deltas
     * @param list<TariffSegment> $segments
     * @return array<string, mixed>
     */
    private function buildDynamicResponse(array $deltas, array $segments, int $days, bool $comparison = false): array
    {
        // Déterminer la simulation sur les grilles contractuelles, même si les prix
        // sont désactivés ou absents. Ne jamais modifier les grilles du repository.
        $simulated = $this->dynamicSegmentIndexes($segments) === [];
        if ($comparison) {
            foreach ($segments as $i => $segment) {
                $grid = $segment->grid;
                if (!$grid->isMonthlyIndexed()) {
                    continue;
                }
                $simulated = true;
                $segments[$i] = new TariffSegment(
                    new TariffGrid(
                        id: $grid->id,
                        energyType: $grid->energyType,
                        name: $grid->name,
                        validFrom: $grid->validFrom,
                        validTo: $grid->validTo,
                        lines: $grid->lines,
                        pcsCoefficient: $grid->pcsCoefficient,
                        userId: $grid->userId,
                        country: $grid->country,
                        currency: $grid->currency,
                        vatRate: $grid->vatRate,
                        pricingMode: 'dynamic_quarter',
                        loadProfileCode: $grid->loadProfileCode,
                    ),
                    $segment->from,
                    $segment->to,
                    $segment->days,
                );
            }
        }

        if ($this->dynamicPriceRepo === null || !$this->dynamicEnabled) {
            return self::unavailable('Tarif dynamique non configuré.', 'dash.reason.dynamic_not_configured')
                + ['is_simulation' => $simulated];
        }

        $all      = array_keys($segments);
        $response = $this->buildResponse(
            $deltas,
            $segments,
            $days,
            $all,
            $this->quantitiesPerSegment($deltas, $segments, $days),
            strict: true,
        );

        $response['is_simulation'] = $simulated;

        return $response;
    }

    /**
     * Corps commun des deux constructions : croise la conso avec les prix de marché
     * sur les sous-périodes `$dynamicIndexes`, applique le tarif fournisseur classique
     * sur les autres, et agrège le tout. Les composants non-énergie (abonnement,
     * distribution, taxes, injection) sont pris dans la grille de chaque sous-période
     * quel que soit son mode.
     *
     * Le pas de calcul est celui de {@see resolveDynamicSeries()} : quart d'heure quand
     * les données le permettent, heure sinon. Le reste est indifférent au pas — un
     * « créneau » est une clé de période UTC et une quantité.
     *
     * Le prix spot brut n'est jamais facturé tel quel : la formule du contrat
     * (coefficient × spot + marge) est appliquée créneau par créneau via SpotFormula
     * (#228), avec des paramètres résolus par sous-période tarifaire.
     *
     * @param array<string, mixed> $deltas
     * @param list<TariffSegment> $segments
     * @param list<int> $dynamicIndexes Sous-périodes à indexer au spot (vide = tout classique).
     * @param list<array<string, float>> $quantities Quantités par sous-période
     *        ({@see quantitiesPerSegment()}). Résolues par l'appelant et transmises
     *        telles quelles au repli classique : le calcul consomme au plus une fois
     *        les relevés, même quand une série de prix indisponible fait basculer la
     *        voie dynamique vers la voie fournisseur.
     * @param bool $strict true : une série de prix inexploitable rend `available: false`.
     *                     false : elle fait retomber les sous-périodes dynamiques sur le
     *                     tarif fournisseur, la réponse restant disponible et motivée.
     * @return array<string, mixed>
     */
    private function buildResponse(array $deltas, array $segments, int $days, array $dynamicIndexes, array $quantities, bool $strict = false): array
    {
        if ($dynamicIndexes === []) {
            return $this->classicResponse($deltas, $segments, $days, $quantities, null);
        }

        // Une période ne peut être résolue que dans UNE famille d'indexation (#93) :
        // mêler des sous-périodes facturées au créneau et d'autres à la moyenne du mois
        // n'est pas une approximation, c'est une erreur de modèle. Les sous-périodes de
        // l'autre famille repassent au tarif fournisseur, et `is_mixed` le signale de
        // lui-même. Les mélanges horaire/quart-horaire, eux, restent intacts : ils
        // partagent la même famille et leur écart n'est qu'un pas de temps.
        $dynamicIndexes = $this->sameFamilyIndexes($segments, $dynamicIndexes);

        $isDynamic = array_fill_keys($dynamicIndexes, true);
        $window    = $this->dynamicWindow($deltas, $segments, $dynamicIndexes);

        // Grille de la sous-période indexée dominante : elle porte le profil de
        // pondération du contrat (#93), comme elle porte déjà la formule et la TVA.
        $series = $this->resolveDynamicSeries(
            $window[0],
            $window[1],
            $this->requestedResolutionMode($segments, $dynamicIndexes),
            $segments[$this->dominantIndex($segments, $dynamicIndexes)]->grid,
        );
        if (isset($series['reason'])) {
            // Aucune série exploitable : en facturation, la période reste due — elle
            // repasse intégralement au tarif fournisseur, motif à l'appui, plutôt que
            // de disparaître du dashboard le temps qu'un cron rattrape les prix.
            return $strict
                ? ['available' => false] + $series
                : $this->classicResponse($deltas, $segments, $days, $quantities, $series['reason'], $series['reason_key'] ?? null);
        }

        /** @var list<array{slot: string, import_kwh: float}> $slots */
        $slots = $series['slots'];
        /** @var array<string, float> $prices */
        $prices      = $series['prices'];
        $priceSource = $series['price_source'];

        // Formule d'indexation par sous-période (#228) : coefficient et marge sont des
        // lignes de la grille, donc ils changent avec elle. Résolu une fois par segment
        // plutôt qu'à chaque heure.
        $formulas = array_map(
            fn (TariffSegment $s): SpotFormula => $this->formulaResolver->resolve($s->grid, $this->supplierMarkupPerKwh),
            $segments,
        );

        $energyTtc  = 0.0;
        $totalKwh   = 0.0;
        $coveredKwh = 0.0;
        // Décomposition de la part énergie selon les deux inconnues de la formule (#229) :
        // energy_ttc = coefficient × indexedBaseTtc + offset × coveredKwh + uncoveredTtc.
        // Les deux premiers termes varient avec la formule, le troisième non — c'est ce qui
        // rend le rapprochement facture résoluble sans rejouer la boucle heure par heure.
        $indexedBaseTtc = 0.0;
        $uncoveredTtc   = 0.0;
        /** @var array<string, array{day: string, import_kwh: float, energy_dynamic: float}> $daily */
        $daily = [];
        // Énergie dynamique ventilée par sous-période tarifaire : ici pas de prorata,
        // chaque créneau est rattaché à sa sous-période par sa date réelle (#196).
        $energyBySegment = array_fill(0, count($segments), 0.0);

        foreach ($slots as $row) {
            $slot = $row['slot'];
            $kwh  = $row['import_kwh'];

            $segmentIndex = $this->segmentIndexForHour($segments, $slot);

            // Créneau d'une sous-période restée au tarif fournisseur : son coût vient
            // du prorata classique, pas du prix de marché. L'ignorer ici évite aussi
            // de diluer coverage_pct et avg_price_kwh, qui ne décrivent que la part
            // réellement indexée.
            if (!isset($isDynamic[$segmentIndex])) {
                continue;
            }

            $totalKwh += $kwh;

            if (isset($prices[$slot])) {
                // TVA de la grille de CETTE sous-période (#232) : source unique du taux,
                // et versionnée — un passage de 21 % à 6 % en cours de période s'applique
                // à partir de sa date, sans réécrire l'avant.
                $vatRate     = $segments[$segmentIndex]->grid->vatRate;
                $rateTtc     = $formulas[$segmentIndex]->rateTtc($prices[$slot], $vatRate);
                $coveredKwh += $kwh;
                // Base indexée AVANT coefficient et offset, avec la même TVA que rateTtc().
                $indexedBaseTtc += $kwh * $prices[$slot] * (1.0 + $vatRate / 100.0);
            } else {
                // Créneau sans prix dynamique → repli sur le tarif fournisseur classique
                // (déjà TTC) de la grille applicable à CE créneau.
                $rateTtc       = $this->classicEnergyRateForHour($slot, $segments[$segmentIndex]->grid->toTariffArray());
                $uncoveredTtc += $kwh * $rateTtc;
            }

            $lineCost   = $kwh * $rateTtc;
            $energyTtc += $lineCost;
            $energyBySegment[$segmentIndex] += $lineCost;

            $day = substr($slot, 0, 10);
            if (!isset($daily[$day])) {
                $daily[$day] = ['day' => $day, 'import_kwh' => 0.0, 'energy_dynamic' => 0.0];
            }
            $daily[$day]['import_kwh']     += $kwh;
            $daily[$day]['energy_dynamic'] += $lineCost;
        }

        // Chaque sous-période dans son mode : la variante dynamique remplace les lignes
        // d'énergie fournisseur par le montant indexé, la classique les conserve. Tout
        // le reste de la grille (abonnement, distribution, taxes, injection) est traité
        // identiquement dans les deux cas.
        $breakdowns = [];
        foreach ($segments as $i => $segment) {
            $qty = $quantities[$i];

            $breakdowns[] = isset($isDynamic[$i])
                ? $this->calculator->calculateElectricityCostDynamic(
                    kwhT1:            $qty['prelev_jour'],
                    kwhT2:            $qty['prelev_nuit'],
                    kwhExportT1:      $qty['injec_jour'],
                    kwhExportT2:      $qty['injec_nuit'],
                    days:             $segment->days,
                    tariff:           $segment->grid->toCalculationTariff(),
                    dynamicEnergyTtc: $energyBySegment[$i],
                    kwhSolar:         $qty['solar'],
                    monthsOverride:   $this->monthsOverride($segments, $days, $segment),
                )
                : $this->calculator->calculateElectricityCost(
                    kwhT1:          $qty['prelev_jour'],
                    kwhT2:          $qty['prelev_nuit'],
                    kwhExportT1:    $qty['injec_jour'],
                    kwhExportT2:    $qty['injec_nuit'],
                    days:           $segment->days,
                    tariff:         $segment->grid->toCalculationTariff(),
                    kwhSolar:       $qty['solar'],
                    monthsOverride: $this->monthsOverride($segments, $days, $segment),
                );
        }

        $dailyOut = array_values(array_map(
            static fn (array $d): array => [
                'day'            => $d['day'],
                'import_kwh'     => round($d['import_kwh'], 3),
                'energy_dynamic' => round($d['energy_dynamic'], 2),
            ],
            $daily
        ));

        // Sous-période la plus longue : les champs qui ne peuvent porter qu'une valeur
        // (tariff_rates) en désignent une seule. Pour la formule d'indexation, c'est la
        // plus longue des sous-périodes DYNAMIQUES — exposer celle d'une grille fixe
        // afficherait un coefficient qui n'a servi à rien.
        $dominant    = $this->dominantIndex($segments);
        $dominantDyn = $this->dominantIndex($segments, $dynamicIndexes);
        $requested   = $this->requestedResolutionMode($segments, $dynamicIndexes);

        return [
            'available'      => true,
            'period_from'    => $deltas['from'],
            'period_to'      => $deltas['to'],
            'days'           => $days,
            // Mode de la sous-période dynamique dominante : valeur scalaire attendue
            // par l'UI. `pricing_modes` porte le détail quand la période en mélange
            // plusieurs (#245).
            'pricing_mode'   => $requested,
            'pricing_modes'  => $this->pricingModesMeta($segments, $dynamicIndexes),
            'is_mixed'       => count($dynamicIndexes) < count($segments),
            'dynamic_days'   => $this->daysOf($segments, $dynamicIndexes),
            // Résolution EFFECTIVE du calcul, à distinguer de celle demandée par le
            // mode : un utilisateur en 'dynamic_quarter' doit voir qu'il a été
            // facturé à l'heure, et pourquoi, plutôt que de croire au quart d'heure.
            'resolution'           => $series['resolution'],
            'resolution_requested' => match ($requested) {
                'dynamic_quarter' => 'quarter',
                'indexed_monthly' => 'monthly',
                default           => 'hourly',
            },
            'resolution_fallback'  => $series['fallback'],
            'price_source'   => $priceSource,
            'tariff_name'    => $this->tariffName($segments),
            'currency'        => $segments[0]->grid->currency,
            'tariff_rates'   => $segments[$dominant]->grid->toTariffArray(),
            'tariff_segments' => $this->segmentsMeta($segments, $breakdowns),
            'deltas'         => $deltas,
            'formula'        => $this->formulaMeta($segments[$dominantDyn], $formulas[$dominantDyn]),
            'spot_base'      => $this->spotBaseMeta($indexedBaseTtc, $coveredKwh, $uncoveredTtc, $formulas, $segments, $dynamicIndexes),
            ...$this->monthlyMeta($series),
            'energy_dynamic' => round($energyTtc, 2),
            // Rapportés à la seule consommation des sous-périodes indexées : sur une
            // période mixte, y inclure les jours au tarif fournisseur ferait passer la
            // couverture pour lacunaire alors qu'elle est complète.
            'avg_price_kwh'  => $totalKwh > 0.0 ? round($energyTtc / $totalKwh, 6) : null,
            'coverage_pct'   => $totalKwh > 0.0 ? round($coveredKwh / $totalKwh * 100.0, 1) : 0.0,
            'matched_kwh'    => round($totalKwh, 3),
            'cost'           => $this->aggregator->aggregate($breakdowns),
            'daily'          => $dailyOut,
        ];
    }

    /**
     * Réponse sans aucune part indexée : toutes les sous-périodes au tarif fournisseur.
     *
     * @param array<string, mixed> $deltas
     * @param list<TariffSegment> $segments
     * @param list<array<string, float>> $quantities Quantités par sous-période ({@see quantitiesPerSegment()}).
     * @param ?string $dynamicUnavailableReason Motif quand des sous-périodes étaient
     *        bien dynamiques mais qu'aucun prix n'était exploitable — la période est
     *        alors facturée au tarif fournisseur, ce que l'UI doit pouvoir dire.
     * @param ?string $dynamicUnavailableReasonKey Clé du message de repli affiché au tableau de bord.
     * @return array<string, mixed>
     */
    private function classicResponse(
        array $deltas,
        array $segments,
        int $days,
        array $quantities,
        ?string $dynamicUnavailableReason,
        ?string $dynamicUnavailableReasonKey = null,
    ): array {
        $breakdowns = [];
        foreach ($segments as $i => $segment) {
            $qty = $quantities[$i];

            $breakdowns[] = $this->calculator->calculateElectricityCost(
                kwhT1:          $qty['prelev_jour'],
                kwhT2:          $qty['prelev_nuit'],
                kwhExportT1:    $qty['injec_jour'],
                kwhExportT2:    $qty['injec_nuit'],
                days:           $segment->days,
                tariff:         $segment->grid->toCalculationTariff(),
                kwhSolar:       $qty['solar'],
                monthsOverride: $this->monthsOverride($segments, $days, $segment),
            );
        }

        $response = [
            'available'       => true,
            'period_from'     => $deltas['from'],
            'period_to'       => $deltas['to'],
            'days'            => $days,
            'pricing_mode'    => TariffGrid::PRICING_MODE_DEFAULT,
            'pricing_modes'   => $this->pricingModesMeta($segments, []),
            'is_mixed'        => false,
            'dynamic_days'    => 0,
            'tariff_name'     => $this->tariffName($segments),
            'currency'        => $segments[0]->grid->currency,
            'tariff_rates'    => $this->dominantGrid($segments)->toTariffArray(),
            'tariff_segments' => $this->segmentsMeta($segments, $breakdowns),
            'deltas'          => $deltas,
            'cost'            => $this->aggregator->aggregate($breakdowns),
        ];

        if ($dynamicUnavailableReason !== null) {
            $response['dynamic_unavailable_reason'] = $dynamicUnavailableReason;
        }
        if ($dynamicUnavailableReasonKey !== null) {
            $response['dynamic_unavailable_reason_key'] = $dynamicUnavailableReasonKey;
        }

        return $response;
    }

    /**
     * Restreint les sous-périodes indexées à une seule FAMILLE d'indexation (#93) :
     * celle de la sous-période dominante.
     *
     * Deux familles coexistent — prix propre à chaque créneau (`dynamic_*`) et moyenne
     * de marché plate sur la période (`indexed_*`). Une sous-période `fixed` ne se
     * rencontre ici qu'en projection forcée, où elle est annoncée au pas horaire
     * ({@see projectedMode()}) : elle appartient donc à la famille « au créneau ».
     *
     * @param list<TariffSegment> $segments
     * @param list<int> $dynamicIndexes
     * @return list<int>
     */
    private function sameFamilyIndexes(array $segments, array $dynamicIndexes): array
    {
        $dominantMonthly = $segments[$this->dominantIndex($segments, $dynamicIndexes)]->grid->isMonthlyIndexed();

        $kept = [];
        foreach ($dynamicIndexes as $i) {
            if ($segments[$i]->grid->isMonthlyIndexed() === $dominantMonthly) {
                $kept[] = $i;
            }
        }

        return $kept;
    }

    /**
     * Champs propres au prix unitaire mensuel, ajoutés à la réponse (#93).
     *
     * `load_weighting` expose le repli le plus éloigné du profil contractuel :
     * un seul mois sans RLP doit rester visible sur toute la période.
     *
     * Les trois clés sont présentes même hors mode mensuel (à `null` / vide), pour que
     * les consommateurs n'aient pas à distinguer « champ absent » de « non pondéré ».
     *
     * @param array<string, mixed> $series
     * @return array{load_weighting: ?string, monthly_prices: list<array<string, mixed>>, monthly_partial: bool}
     */
    private function monthlyMeta(array $series): array
    {
        /** @var list<MonthlyIndexedPrice> $monthly */
        $monthly = $series['monthly'] ?? [];
        if ($monthly === []) {
            return ['load_weighting' => null, 'monthly_prices' => [], 'monthly_partial' => false];
        }

        $ranks = [
            LoadWeighting::StandardProfile->value => 0,
            LoadWeighting::ActualLoad->value      => 1,
            LoadWeighting::Baseload->value        => 2,
        ];

        $coarsest = $monthly[0]->weighting;
        $partial  = false;
        foreach ($monthly as $price) {
            if ($ranks[$price->weighting->value] > $ranks[$coarsest->value]) {
                $coarsest = $price->weighting;
            }
            $partial = $partial || $price->partial;
        }

        return [
            'load_weighting'  => $coarsest->value,
            'monthly_prices'  => array_map(static fn (MonthlyIndexedPrice $p): array => $p->toArray(), $monthly),
            'monthly_partial' => $partial,
        ];
    }

    /**
     * Sous-périodes dont la grille indexe l'énergie sur le prix de marché, ET pour
     * lesquelles le calcul dynamique est réellement possible.
     *
     * Le kill-switch serveur et l'absence de dépôt de prix ramènent la liste à vide :
     * une grille dynamique est alors calculée comme une grille fixe, sans que rien ne
     * soit modifié en base — le mode ressort intact si le serveur réactive les prix.
     *
     * @param list<TariffSegment> $segments
     * @return list<int>
     */
    private function dynamicSegmentIndexes(array $segments): array
    {
        if (!$this->dynamicEnabled || $this->dynamicPriceRepo === null) {
            return [];
        }

        $indexes = [];
        foreach ($segments as $i => $segment) {
            if ($segment->grid->isDynamic()) {
                $indexes[] = $i;
            }
        }

        return $indexes;
    }

    /**
     * Fenêtre sur laquelle chercher des prix : l'intersection des relevés et des
     * sous-périodes dynamiques, plutôt que la période entière.
     *
     * Sans cette restriction, les jours au tarif fournisseur compteraient dans les
     * seuils de couverture de {@see resolveDynamicSeries()} : un mois passé en
     * dynamique le 20 serait déclaré « sans prix » à cause de ses 19 premiers jours,
     * qui n'en ont pourtant aucun besoin.
     *
     * Approximation assumée quand les sous-périodes dynamiques ne sont pas contiguës
     * (dynamique → fixe → dynamique, ce qui suppose deux changements de contrat) : la
     * fenêtre englobe alors le segment fixe intercalé. Cela ne peut influer que sur le
     * CHOIX de la série de prix ; la valorisation, elle, reste filtrée segment par
     * segment.
     *
     * Les frontières INTERNES suivent le fuseau du contrat, comme
     * {@see segmentBoundaries()} : une frontière restée en UTC serait plus ÉTROITE que
     * la sous-période qu'elle sert, et les créneaux tombés dans l'écart ne seraient
     * facturés nulle part — ni en indexé, faute d'être remontés par
     * {@see resolveDynamicSeries()}, ni au tarif fournisseur,
     * `calculateElectricityCostDynamic()` remplaçant les lignes d'énergie de la grille
     * par `dynamicEnergyTtc` (#16).
     *
     * Les bornes EXTERNES, elles, restent celles de la période. {@see segmentIndexForHour()}
     * rattache au dernier segment tout créneau postérieur à sa date de fin, et au premier
     * tout créneau antérieur : les caler sur le jour civil du contrat les sortirait de la
     * fenêtre alors qu'ils sont bel et bien facturés dans la sous-période — la période
     * est bornée en UTC (mois calendaire), le contrat non, et l'écart vaut l'offset du
     * fuseau (2 h en été à Bruxelles, 4 h à New York).
     *
     * @param array<string, mixed> $deltas
     * @param list<TariffSegment> $segments
     * @param list<int> $dynamicIndexes  Non vide.
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    private function dynamicWindow(array $deltas, array $segments, array $dynamicIndexes): array
    {
        $firstIndex = $dynamicIndexes[0];
        $lastIndex  = $dynamicIndexes[count($dynamicIndexes) - 1];
        $first      = $segments[$firstIndex];
        $last       = $segments[$lastIndex];

        $from = Dates::fromDbString((string) $deltas['from']);
        $to   = Dates::fromDbString((string) $deltas['to']);

        // `$last->to` est le dernier jour INCLUS : la fenêtre court jusqu'à la veille
        // du minuit qui l'achève, toujours dans le fuseau du contrat.
        $firstStart = $firstIndex === 0
            ? $from
            : Dates::startOfDayIn($first->from->format('Y-m-d'), $this->tariffTimezone);
        $lastEnd    = $lastIndex === count($segments) - 1
            ? $to
            : Dates::startOfDayIn($last->to->modify('+1 day')->format('Y-m-d'), $this->tariffTimezone)
                ->modify('-1 second');

        return [
            max($from, $firstStart),
            min($to, $lastEnd),
        ];
    }

    /**
     * Mode dictant la résolution demandée : celui de la plus longue sous-période
     * dynamique. Une période mêlant 'dynamic_hourly' et 'dynamic_quarter' — deux
     * contrats dynamiques successifs de granularités différentes — est donc résolue
     * dans le mode majoritaire, comme `tariff_rates` l'est déjà pour la grille.
     *
     * @param list<TariffSegment> $segments
     * @param list<int> $dynamicIndexes
     */
    private function requestedResolutionMode(array $segments, array $dynamicIndexes): string
    {
        return self::projectedMode($segments[$this->dominantIndex($segments, $dynamicIndexes)]->grid->pricingMode);
    }

    /**
     * Mode exposé pour une sous-période indexée au spot.
     *
     * Une sous-période indexée dont la grille est pourtant 'fixed' ne peut venir que
     * d'une projection forcée ({@see buildDynamicResponse()}) : elle est alors annoncée
     * — et résolue — au pas horaire, le seul qui ne présuppose rien des données. Rendre
     * 'fixed' ici ferait mentir `pricing_mode` sur un montant qui, lui, est bien indexé.
     */
    private static function projectedMode(string $gridMode): string
    {
        return $gridMode === TariffGrid::PRICING_MODE_DEFAULT ? 'dynamic_hourly' : $gridMode;
    }

    /**
     * Détail des modes appliqués, sous-période par sous-période : ce qui permet à
     * l'UI d'annoncer « N jours en dynamique » sur un mois de bascule.
     *
     * @param list<TariffSegment> $segments
     * @param list<int> $dynamicIndexes
     * @return list<array{from: string, to: string, days: int, mode: string}>
     */
    private function pricingModesMeta(array $segments, array $dynamicIndexes): array
    {
        $isDynamic = array_fill_keys($dynamicIndexes, true);

        $meta = [];
        foreach ($segments as $i => $segment) {
            $meta[] = [
                'from' => $segment->from->format('Y-m-d'),
                'to'   => $segment->to->format('Y-m-d'),
                'days' => $segment->days,
                // Mode EFFECTIVEMENT appliqué : une grille dynamique sur un serveur
                // qui n'importe pas de prix ressort 'fixed', comme elle est calculée.
                'mode' => isset($isDynamic[$i])
                    ? self::projectedMode($segment->grid->pricingMode)
                    : TariffGrid::PRICING_MODE_DEFAULT,
            ];
        }

        return $meta;
    }

    /**
     * Nombre de jours couverts par une sélection de sous-périodes.
     *
     * @param list<TariffSegment> $segments
     * @param list<int> $indexes
     */
    private function daysOf(array $segments, array $indexes): int
    {
        $days = 0;
        foreach ($indexes as $i) {
            $days += $segments[$i]->days;
        }

        return $days;
    }

    /**
     * Choisit le pas de calcul du tarif dynamique et la série de prix associée, sur
     * la cascade quart natif → horaire natif → moyenne horaire (#230).
     *
     * Le quart d'heure n'est retenu qu'à deux conditions cumulatives, mesurées sur la
     * consommation réelle et non sur la simple existence des données : les prix PT15M
     * couvrent la période, et les relevés sont réellement au pas de 15 min
     * ({@see self::QUARTER_READINGS_MIN_PCT} pour les deux seuils). Sans relevés 15 min,
     * le calcul facturerait un profil de consommation reconstruit par étalement. Sans
     * couverture de prix, c'est pire qu'un simple retour à l'horaire : les créneaux
     * sans prix 15 min ne retombent pas sur le spot horaire mais sur le tarif
     * fournisseur CLASSIQUE, si bien qu'un seul point PT15M publié — un mois de
     * bascule MTU15, un cron qui n'a rétro-rempli que les derniers jours — suffirait à
     * faire facturer presque tout le mois hors du tarif dynamique. `fallback` dit
     * laquelle des deux conditions a manqué.
     *
     * Le mode 'dynamic_hourly' court-circuite tout cela et garde son comportement
     * historique, prix horaire natif d'abord, moyenne des 15 min ensuite.
     *
     * @param string $requestedMode Mode de la sous-période dynamique dominante (#245).
     * @return array{resolution: string, price_source: string, prices: array<string, float>,
     *               slots: list<array{slot: string, import_kwh: float}>, fallback: ?string,
     *               monthly?: list<MonthlyIndexedPrice>}
     *         |array{reason: string, reason_key?: string} Motif d'indisponibilité si la série est inexploitable.
     */
    private function resolveDynamicSeries(DateTimeImmutable $from, DateTimeImmutable $to, string $requestedMode, ?TariffGrid $indexedGrid = null): array
    {
        // +1 h : la borne haute des deltas est le dernier relevé, dont le créneau de
        // prix commence avant lui — l'élargir garantit de couvrir ce dernier créneau.
        $to1      = $to->modify('+1 hour');
        $repo     = $this->dynamicPriceRepo;
        $fallback = null;

        // Contrat à prix unitaire mensuel (#93) : la série n'est pas une suite de prix
        // de créneaux mais une CARTE PLATE — tous les créneaux d'un même mois portent la
        // moyenne pondérée de ce mois. Le reste de buildResponse() est indifférent à
        // cette uniformité : un « créneau » y est une clé et une quantité.
        if ($requestedMode === 'indexed_monthly') {
            return $this->resolveMonthlyIndexedSeries($from, $to, $to1, $indexedGrid);
        }

        if ($requestedMode === 'dynamic_quarter' && $repo !== null) {
            $quarterPrices = $repo->getQuarterPrices($from, $to1);
            $quarterSlots  = $quarterPrices === [] ? [] : $this->legacyRepo->getQuarterImportDeltas($from, $to);

            if ($quarterSlots !== []
                && $this->weightedShare($quarterSlots, static fn (array $s): bool =>
                    $s['measurement_resolution_min'] !== null && $s['measurement_resolution_min'] <= 15
                )
                   < self::QUARTER_READINGS_MIN_PCT
            ) {
                $fallback = 'readings_not_quarter';
            } elseif ($quarterPrices === []
                || $this->weightedShare($quarterSlots, static fn (array $s): bool => isset($quarterPrices[$s['quarter']]))
                   < self::PRICE_COVERAGE_MIN_PCT
            ) {
                $fallback = 'no_quarter_prices';
            } else {
                return [
                    'resolution'   => 'quarter',
                    'price_source' => 'native_quarter',
                    'prices'       => $quarterPrices,
                    'slots'        => array_map(
                        static fn (array $r): array => ['slot' => $r['quarter'], 'import_kwh' => $r['import_kwh']],
                        $quarterSlots,
                    ),
                    'fallback'     => null,
                ];
            }
        }

        $hourlyImport = $this->legacyRepo->getHourlyImportDeltas($from, $to);
        if ($hourlyImport === []) {
            return ['reason' => 'Pas de relevés horaires sur la période.'];
        }

        // Prix horaire NATIF (PT60M) d'abord — ENTSO-E publie un prix horaire propre,
        // distinct de la moyenne des points 15 min.
        //
        // Le repli sur la moyenne horaire se décide sur la COUVERTURE, pas sur une
        // série vide : un mois à cheval sur la bascule MTU15 a des heures natives sur
        // sa première moitié et des points 15 min sur la seconde. Ne regarder que
        // « natif vide ? » ferait facturer la seconde moitié au tarif fournisseur
        // classique, sans que `price_source` en dise rien, alors que la moyenne
        // horaire, elle, agrège les deux résolutions et couvre tout le mois.
        $prices      = $repo?->getHourlyPrices($from, $to1) ?? [];
        $priceSource = 'native_hourly';
        $covered     = $this->weightedShare($hourlyImport, static fn (array $r): bool => isset($prices[$r['hour']]));

        if ($covered < self::PRICE_COVERAGE_MIN_PCT) {
            $average = $repo?->getAveragePriceByHour($from, $to1) ?? [];
            // Le natif reste prioritaire à couverture égale : c'est le prix publié pour
            // l'heure, pas une moyenne reconstruite de ses quarts. Sauf s'il est vide —
            // une série absente n'est jamais préférable, même à couverture nulle des deux
            // côtés : c'est ce qui distingue « aucun prix » de « prix hors des heures
            // consommées », et l'appelant a besoin des deux cas séparément.
            if ($prices === []
                || $this->weightedShare($hourlyImport, static fn (array $r): bool => isset($average[$r['hour']])) > $covered
            ) {
                $prices      = $average;
                $priceSource = 'avg_hourly';
            }
        }

        if ($prices === []) {
            return ['reason' => 'Aucun prix dynamique pour cette période (lancez cron_dynamic_prices).'];
        }

        return [
            'resolution'   => 'hourly',
            'price_source' => $priceSource,
            'prices'       => $prices,
            'slots'        => array_map(
                static fn (array $r): array => ['slot' => $r['hour'], 'import_kwh' => $r['import_kwh']],
                $hourlyImport,
            ),
            'fallback'     => $fallback,
        ];
    }

    /**
     * Série d'un contrat à prix unitaire MENSUEL indexé (#93).
     *
     * La facturation se fait au créneau horaire, comme en dynamique horaire, mais tous
     * les créneaux d'un même mois portent le MÊME prix : la moyenne pondérée des
     * cotations du mois, prioritairement par le profil RLP du contrat. Sans RLP,
     * la courbe réelle puis la moyenne simple fournissent une estimation signalée.
     * Le comparatif utilise une autre voie, au prix de chaque créneau (#121).
     *
     * La courbe ventilée au pas de 15 min ne sert ici qu'à PONDÉRER, jamais à facturer :
     * sa résolution de mesure indique si elle est compatible avec les cotations du mois.
     *
     * @return array{resolution: string, price_source: string, prices: array<string, float>,
     *               slots: list<array{slot: string, import_kwh: float}>, fallback: ?string,
     *               monthly: list<MonthlyIndexedPrice>}
     *         |array{reason: string, reason_key?: string}
     */
    private function resolveMonthlyIndexedSeries(DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $to1, ?TariffGrid $indexedGrid = null): array
    {
        $repo = $this->dynamicPriceRepo;
        if ($repo === null) {
            return ['reason' => 'Tarif indexé sans source de prix de marché.'];
        }

        $hourlyImport = $this->legacyRepo->getHourlyImportDeltas($from, $to);
        if ($hourlyImport === []) {
            return [
                'reason' => 'Pas assez de relevés de prélèvement T1 et T2 appariés sur la période.',
                'reason_key' => 'dash.warn.monthly_readings_unavailable',
            ];
        }

        $resolved = $this->monthlyIndexedPrices($from, $to, $to1, $indexedGrid);
        if ($resolved['reason'] !== null) {
            return ['reason' => $resolved['reason'], 'reason_key' => self::MONTHLY_PRICES_UNAVAILABLE_KEY];
        }
        $monthly = $resolved['monthly'];

        // Carte plate : chaque créneau facturé reçoit le prix de SON mois. Un créneau
        // d'un mois non résolu reste sans clé et retombe donc sur le tarif fournisseur,
        // alimentant `uncovered_ttc` comme n'importe quel créneau sans prix.
        $prices    = [];
        $kwhByMonth = [];
        foreach ($hourlyImport as $row) {
            $month = substr($row['hour'], 0, 7);
            if (isset($monthly[$month])) {
                $prices[$row['hour']] = $monthly[$month]->priceHtva;
                $kwhByMonth[$month]   = ($kwhByMonth[$month] ?? 0.0) + $row['import_kwh'];
            }
        }

        if ($prices === []) {
            return [
                'reason' => 'Aucun prix dynamique pour cette période (lancez cron_dynamic_prices).',
                'reason_key' => self::MONTHLY_PRICES_UNAVAILABLE_KEY,
            ];
        }

        // Seuls les mois REELLEMENT facturés sont exposés : un mois résolu mais sans
        // aucun créneau de consommation ne doit pas peser sur la pondération annoncée.
        $monthly = array_intersect_key($monthly, $kwhByMonth);

        return [
            'resolution'   => 'monthly',
            // Série du mois le plus consommateur : les champs scalaires de la réponse
            // n'en portent qu'une, comme `tariff_rates` ne porte qu'une grille.
            'price_source' => $monthly[$this->heaviestMonth($kwhByMonth)]->priceSource,
            'prices'       => $prices,
            'slots'        => array_map(
                static fn (array $r): array => ['slot' => $r['hour'], 'import_kwh' => $r['import_kwh']],
                $hourlyImport,
            ),
            'fallback'     => null,
            'monthly'      => array_values($monthly),
        ];
    }

    /**
     * Prix et taux énergie mensuels, indépendants des créneaux de facturation.
     * Une courbe réseau absente laisse la cascade profil standard → baseload agir.
     * Les bornes UTC sont inclusives au début et exclusives à la fin.
     *
     * @return array<string, array{price: MonthlyIndexedPrice, energy_rate_ttc: float, coefficient_rejected: bool}>
     */
    public function monthlyIndexedRates(TariffGrid $grid, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (!$grid->isMonthlyIndexed() || !$this->dynamicEnabled || $to <= $from) {
            return [];
        }

        $formula = $this->formulaResolver->resolve($grid, $this->supplierMarkupPerKwh);
        $rates = [];
        $resolved = $this->monthlyIndexedPrices($from, $to, $to, $grid);
        foreach ($resolved['monthly'] as $month => $price) {
            $rates[$month] = [
                'price' => $price,
                'energy_rate_ttc' => $formula->rateTtc($price->priceHtva, $grid->vatRate),
                'coefficient_rejected' => $formula->coefficientRejected,
            ];
        }

        return $rates;
    }

    /** @return array{monthly: array<string, MonthlyIndexedPrice>, reason: ?string} */
    private function monthlyIndexedPrices(DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $to1, ?TariffGrid $indexedGrid): array
    {
        $repo = $this->dynamicPriceRepo;
        if ($repo === null) {
            return ['monthly' => [], 'reason' => 'Tarif indexé sans source de prix de marché.'];
        }

        // Candidats ordonnés par préférence : le quart natif décrit le mois plus finement
        // que l'heure, et la moyenne horaire reconstruite ne vient qu'en dernier.
        $candidates = [];
        foreach ([
            ['source' => 'native_quarter', 'resolution_min' => 15, 'prices' => $repo->getQuarterPrices($from, $to1)],
            ['source' => 'native_hourly',  'resolution_min' => 60, 'prices' => $repo->getHourlyPrices($from, $to1)],
            ['source' => 'avg_hourly',     'resolution_min' => 60, 'prices' => $repo->getAveragePriceByHour($from, $to1)],
        ] as $candidate) {
            if ($candidate['prices'] !== []) {
                $candidates[] = $candidate;
            }
        }

        if ($candidates === []) {
            return ['monthly' => [], 'reason' => 'Aucun prix dynamique pour cette période (lancez cron_dynamic_prices).'];
        }

        $load = array_map(
            static fn (array $r): array => [
                'slot'       => $r['quarter'],
                'import_kwh' => $r['import_kwh'],
                'measurement_resolution_min' => $r['measurement_resolution_min'],
            ],
            $this->legacyRepo->getQuarterImportDeltas($from, $to),
        );

        // Profil de pondération du contrat (#93), premier niveau de la cascade. Absent
        // du contrat ou absent de la base, la cascade se rabat d'elle-même sur la courbe
        // réelle puis le baseload : il n'y a jamais de poids inventés.
        $profileCode    = $indexedGrid?->loadProfileCode;
        $profileWeights = [];
        if ($profileCode !== null && $this->loadProfileRepo !== null) {
            // `$indexedGrid` est non nul ici : c'est lui qui a fourni $profileCode.
            $country = $indexedGrid->country ?? LoadProfileRepository::DEFAULT_COUNTRY;
            // Le pas de 15 min d'abord : il s'agrège vers l'heure si la série de
            // cotations retenue est horaire, alors que l'inverse est impossible.
            $profileWeights = $this->loadProfileRepo->weightsBetween($profileCode, $country, $from, $to1, 15);
            if ($profileWeights === []) {
                $profileWeights = $this->loadProfileRepo->weightsBetween($profileCode, $country, $from, $to1, 60);
            }
        }

        // Fenêtre de FACTURATION ($to, pas $to1) : l'heure ajoutée ne sert qu'à aller
        // chercher la cotation du dernier créneau. La passer ici ferait naître un mois
        // suivant d'une heure, trivialement « couvert » par une seule cotation, qui
        // remonterait ensuite comme mois partiel au baseload.
        $monthly = $this->monthlyCalculator->perMonth($from, $to, $candidates, $load, $profileWeights, $profileCode);

        return [
            'monthly' => $monthly,
            'reason' => $monthly === [] ? 'Cotations trop lacunaires pour calculer une moyenne mensuelle.' : null,
        ];
    }

    /**
     * Mois portant le plus de kWh ; à consommation nulle partout, le premier rencontré
     * — il faut bien désigner un mois, et l'ordre des relevés est chronologique.
     *
     * @param array<string, float> $kwhByMonth
     */
    private function heaviestMonth(array $kwhByMonth): string
    {
        $best = array_key_first($kwhByMonth);
        foreach ($kwhByMonth as $month => $kwh) {
            if ($kwh > $kwhByMonth[$best]) {
                $best = $month;
            }
        }

        return (string) $best;
    }

    /**
     * Part (en %) de la consommation portée par les créneaux vérifiant $matches —
     * mesurés au pas de 15 min, ou disposant d'un prix. Pondérer par les kWh plutôt
     * que compter les créneaux est ce qui rend le seuil pertinent : ce sont les
     * kilowattheures qui sont facturés, pas les cases du calendrier.
     *
     * Sur une période sans consommation (index stable), le ratio en kWh n'a pas de
     * sens : on retombe sur la proportion de créneaux, pour ne pas annoncer un repli
     * alors que les données sont bien là.
     *
     * @param array<int, array<string, mixed>> $slots Créneaux horaires ou quart-horaires.
     * @param callable(array<string, mixed>): bool $matches
     */
    private function weightedShare(array $slots, callable $matches): float
    {
        if ($slots === []) {
            return 0.0;
        }

        $total   = 0.0;
        $matched = 0.0;
        $count   = 0;
        foreach ($slots as $slot) {
            $kwh    = (float) $slot['import_kwh'];
            $total += $kwh;
            if ($matches($slot)) {
                $matched += $kwh;
                $count++;
            }
        }

        return $total > 0.0
            ? $matched / $total * 100.0
            : $count / count($slots) * 100.0;
    }

    /**
     * Formule d'indexation exposée au dashboard, pour que l'utilisateur voie ce qui a été
     * appliqué au prix de marché (#228). `offset_source` dit d'où vient la marge (grille
     * ou repli profil) ; `coefficient_rejected` signale un coefficient hors bornes
     * neutralisé, cas où la formule appliquée ne correspond à rien de saisi.
     *
     * @return array<string, float|string|bool>
     */
    private function formulaMeta(TariffSegment $segment, SpotFormula $formula): array
    {
        return [
            'spot_coefficient'     => round($formula->coefficient, 4),
            'spot_offset_ttc'      => round($formula->offsetTtc, 7),
            'vat_rate'             => $segment->grid->vatRate,
            'offset_source'        => $formula->offsetSource,
            'coefficient_rejected' => $formula->coefficientRejected,
        ];
    }

    /**
     * Décomposition de la part énergie selon les inconnues de la formule (#229), pour le
     * rapprochement facture. Invariant garanti par la boucle de buildDynamicResponse() :
     *
     *     energy_dynamic = coefficient × indexed_ttc + offset_ttc × covered_kwh + uncovered_ttc
     *
     * Retrouver (coefficient, offset) à partir d'un montant facturé se ramène donc à une
     * équation linéaire par mois, sans rejouer le croisement conso × prix heure par heure.
     *
     * `formula_uniform` dit si toutes les sous-périodes du mois partagent les mêmes
     * paramètres. Quand elle est fausse, l'invariant ci-dessus n'a plus de solution unique
     * — le mois chevauche deux contrats — et l'appelant doit le signaler plutôt
     * qu'inventer un couple.
     *
     * Le TAUX DE TVA en fait partie, alors qu'il n'apparaît pas dans l'invariant : il sert
     * à l'appelant pour convertir un montant facturé HTVA en TTC. Deux sous-périodes de
     * même formule mais de TVA différente (passage de 21 % à 6 % en cours de mois) rendent
     * cette conversion ambiguë, même si la résolution, elle, resterait exacte.
     *
     * Seules les sous-périodes INDEXÉES entrent dans cette comparaison (#245) : sur un
     * mois de bascule, la formule inexistante d'une grille fixe n'a pas à faire passer
     * la partie dynamique pour non uniforme.
     *
     * @param list<SpotFormula>   $formulas
     * @param list<TariffSegment> $segments Même indexation que $formulas.
     * @param list<int>           $dynamicIndexes Sous-périodes réellement indexées (non vide).
     * @return array{indexed_ttc: float, covered_kwh: float, uncovered_ttc: float, formula_uniform: bool}
     */
    private function spotBaseMeta(
        float $indexedBaseTtc,
        float $coveredKwh,
        float $uncoveredTtc,
        array $formulas,
        array $segments,
        array $dynamicIndexes,
    ): array {
        $uniform = true;
        $ref     = $dynamicIndexes[0];
        foreach ($dynamicIndexes as $i) {
            // Comparaison à tolérance plutôt que stricte : deux grilles portant le même
            // coefficient peuvent le composer différemment (une ligne 1,08 d'un côté,
            // 1,04 × 1,0385 de l'autre) et différer sur le dernier bit sans que les
            // contrats diffèrent réellement. Le seuil est très en dessous de ce qu'un
            // utilisateur peut saisir (7 décimales en base).
            if (!$this->sameParameter($formulas[$i]->coefficient, $formulas[$ref]->coefficient)
                || !$this->sameParameter($formulas[$i]->offsetTtc, $formulas[$ref]->offsetTtc)
                || !$this->sameParameter($segments[$i]->grid->vatRate, $segments[$ref]->grid->vatRate)
            ) {
                $uniform = false;
                break;
            }
        }

        return [
            // 4 décimales : ces montants alimentent une division (résolution du système),
            // arrondir plus court propagerait l'erreur sur le coefficient proposé.
            'indexed_ttc'     => round($indexedBaseTtc, 4),
            'covered_kwh'     => round($coveredKwh, 3),
            'uncovered_ttc'   => round($uncoveredTtc, 4),
            'formula_uniform' => $uniform,
        ];
    }

    /**
     * Deux paramètres tarifaires sont-ils le même ? Tolérance 1e-9, soit deux ordres de
     * grandeur sous la précision de saisie (DECIMAL(12,7)) : un écart réel reste détecté,
     * un artefact de composition en virgule flottante non.
     */
    private function sameParameter(float $a, float $b): bool
    {
        return abs($a - $b) < 1.0e-9;
    }

    /**
     * Tarif fournisseur classique (TTC) applicable à un créneau donné (clé horaire ou
     * quart-horaire), pour le repli des créneaux sans prix dynamique. T1 (jour)
     * 07h–23h, T2 (nuit) sinon.
     *
     * @param array<string, mixed> $tariff
     */
    private function classicEnergyRateForHour(string $hour, array $tariff): float
    {
        // $hour est une clé horaire stockée en UTC (reading_at ; cf. App\Support\Dates).
        // La bascule jour/nuit T1/T2 est définie en heure locale du contrat : on
        // reconvertit vers ce fuseau avant d'extraire l'heure, sinon un relevé de
        // 07h30 belge (05h30 UTC l'été) serait classé à tort en tarif nuit.
        $h = (int) (new DateTimeImmutable($hour, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->tariffTimezone))
            ->format('G');
        $isDay = $h >= 7 && $h < 23;

        // Repli monohoraire (energy_simple/energy_flat) pour les grilles sans T1/T2.
        $flat = $tariff['energy_simple'] ?? $tariff['energy'] ?? 0.0;

        return (float) ($isDay
            ? ($tariff['energy_t1'] ?? $flat)
            : ($tariff['energy_t2'] ?? $flat));
    }
}
