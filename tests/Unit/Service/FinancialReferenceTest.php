<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Domain\ComponentKind;
use App\Domain\EnergyBill;
use App\Domain\TariffGrid;
use App\Domain\TariffLine;
use App\Service\BillReconciliationService;
use App\Service\CostCalculationService;
use App\Service\TariffCalculatorService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeDynamicPriceRepository;
use Tests\Fake\FakeEnergyBillRepository;
use Tests\Fake\FakeGasReadingRepository;
use Tests\Fake\FakeLegacyDailyRepository;
use Tests\Fake\FakeTariffRepository;

/** Cas chiffrés de app/docs/financial-reference-cases.md. */
final class FinancialReferenceTest extends TestCase
{
    private const START = '2026-06-01 00:00:00';
    private const SWITCH = '2026-06-16 00:00:00';
    private const END = '2026-07-01 00:00:00';
    private const HOUR_BEFORE_SWITCH = '2026-06-15 23:00:00';

    public function testNegativeSpotPriceProducesACredit(): void
    {
        $readings = $this->readings(10.0, [
            ['hour' => self::HOUR_BEFORE_SWITCH, 'import_kwh' => 10.0],
        ]);
        $result = $this->service(
            $readings,
            [$this->grid(1, self::START, self::END, 'dynamic_hourly', 21.0)],
            [self::HOUR_BEFORE_SWITCH => -0.10],
        )->estimateMonthElectricity(2026, 6);

        self::assertTrue($result['available']);
        self::assertSame(100.0, $result['coverage_pct']);
        self::assertSame(-1.21, $result['energy_dynamic']);
        $this->assertAmounts($result['cost'], -1.21, -1.00, -0.21, 21.0);
    }

    /**
     * @param array<string, float> $spotPrices
     * @param list<float> $segmentTotals
     */
    #[DataProvider('contractSwitches')]
    public function testHistoricalMonthUsesEachContractsModeAndVat(
        string $firstMode,
        string $secondMode,
        array $spotPrices,
        array $segmentTotals,
        float $ttc,
        float $htva,
        float $vat,
    ): void {
        $readings = $this->readings(30.0, [
            ['hour' => self::HOUR_BEFORE_SWITCH, 'import_kwh' => 15.0],
            ['hour' => self::SWITCH, 'import_kwh' => 15.0],
        ]);
        $readings->indexSeries = ['prelev_jour' => [
            ['at' => self::START, 'index' => 0.0],
            ['at' => self::SWITCH, 'index' => 15.0],
            ['at' => self::END, 'index' => 30.0],
        ]];
        $grids = [
            $this->grid(1, self::START, self::SWITCH, $firstMode, 6.0),
            $this->grid(2, self::SWITCH, self::END, $secondMode, 21.0),
            $this->grid(3, self::END, null, 'fixed', 10.0, 0.90),
        ];
        $result = $this->service($readings, $grids, $spotPrices)->estimateMonthElectricity(2026, 6);

        self::assertTrue($result['available']);
        self::assertTrue($result['is_mixed']);
        self::assertSame(100.0, $result['coverage_pct']);
        self::assertSame([$firstMode, $secondMode], array_column($result['pricing_modes'], 'mode'));
        self::assertSame(['2026-06-01', '2026-06-16'], array_column($result['tariff_segments'], 'from'));
        self::assertSame([15, 15], array_column($result['tariff_segments'], 'days'));
        self::assertSame($segmentTotals, array_column($result['tariff_segments'], 'total'));
        $this->assertAmounts($result['cost'], $ttc, $htva, $vat, null);
    }

    /** @return iterable<string, array{string, string, array<string, float>, list<float>, float, float, float}> */
    public static function contractSwitches(): iterable
    {
        yield 'fixe puis dynamique' => [
            'fixed', 'dynamic_hourly',
            [self::HOUR_BEFORE_SWITCH => 0.90, self::SWITCH => 0.10],
            [3.00, 1.82], 4.82, 4.33, 0.49,
        ];
        yield 'dynamique puis fixe' => [
            'dynamic_hourly', 'fixed',
            [self::HOUR_BEFORE_SWITCH => 0.10, self::SWITCH => 0.90],
            [1.59, 3.00], 4.59, 3.98, 0.61,
        ];
    }

    public function testMonthlyTotalSumsAmountsRoundedForEachTariffPeriod(): void
    {
        $result = $this->service(
            $this->readings(10.0),
            [
                $this->grid(1, self::START, self::SWITCH, 'fixed', 21.0, 0.127),
                $this->grid(2, self::SWITCH, self::END, 'fixed', 21.0, 0.127),
            ],
        )->estimateMonthElectricity(2026, 6);

        // Le prorata donne 5 kWh par grille, soit 0,635 € TTC et 0,52479… € HTVA bruts.
        // Arrondir les sommes brutes au mois donnerait 1,27 € TTC et 1,05 € HTVA.
        self::assertTrue($result['available']);
        self::assertSame([0.64, 0.64], array_column($result['tariff_segments'], 'total'));
        $this->assertAmounts($result['cost'], 1.28, 1.04, 0.24, 21.0);
    }

    public function testMissingSpotPricesPreserveTheSupplierEstimate(): void
    {
        $readings = $this->readings(10.0, [
            ['hour' => self::HOUR_BEFORE_SWITCH, 'import_kwh' => 10.0],
        ]);
        $result = $this->service(
            $readings,
            [$this->grid(1, self::START, self::END, 'dynamic_hourly', 21.0)],
        )->estimateMonthElectricity(2026, 6);

        self::assertTrue($result['available']);
        self::assertSame('fixed', $result['pricing_mode']);
        self::assertStringContainsString('Aucun prix dynamique', $result['dynamic_unavailable_reason']);
        $this->assertAmounts($result['cost'], 2.00, 1.65, 0.35, 21.0);
    }

    public function testMonthWithoutReadingsIsUnavailable(): void
    {
        $result = $this->service(
            new FakeLegacyDailyRepository(),
            [$this->grid(1, self::START, self::END, 'fixed', 21.0)],
        )->estimateMonthElectricity(2026, 6);

        self::assertFalse($result['available']);
        self::assertSame('dash.reason.no_data_month', $result['reason_key']);
        self::assertArrayNotHasKey('cost', $result);
    }

    public function testZeroMeasuredConsumptionWithoutAFixedChargeCostsZero(): void
    {
        $result = $this->service(
            $this->readings(0.0),
            [$this->grid(1, self::START, self::END, 'fixed', 21.0)],
        )->estimateMonthElectricity(2026, 6);

        self::assertTrue($result['available']);
        $this->assertAmounts($result['cost'], 0.0, 0.0, 0.0, 21.0);
    }

    public function testInvoiceRoundedByLineShowsTheExpectedOneCentGap(): void
    {
        $readings = $this->readings(10.0, [
            ['hour' => self::HOUR_BEFORE_SWITCH, 'import_kwh' => 5.0],
            ['hour' => self::SWITCH, 'import_kwh' => 5.0],
        ]);
        $service = $this->service(
            $readings,
            [$this->grid(1, self::START, self::END, 'dynamic_hourly', 21.0)],
            [self::HOUR_BEFORE_SWITCH => 0.10, self::SWITCH => 0.10],
        );
        // Chaque ligne vaut 5 × 0,10 × 1,21 = 0,605 € TTC. La facture de référence
        // additionne 0,61 € + 0,61 €, l'estimation additionne les montants bruts.
        $bills = new FakeEnergyBillRepository([
            new EnergyBill(1, 'electricity', 2026, 6, amountHtva: null, amountTtc: 1.22),
        ]);

        $result = (new BillReconciliationService($bills, $service))->reconcile();

        self::assertCount(1, $result['rows']);
        $row = $result['rows'][0];
        self::assertSame('2026-06', $row['period']);
        self::assertNull($row['skipped']);
        self::assertSame(10.0, $row['covered_kwh']);
        self::assertSame(1.22, $row['billed_ttc']);
        self::assertSame(1.21, $row['computed_ttc']);
        self::assertSame(0.01, $row['gap']);
    }

    public function testCwapeInvoiceDifferenceCanBeReproducedWithLineRoundingAndBilledQuantity(): void
    {
        $calculator = new TariffCalculatorService();
        $nightEnergy = self::tariffLine('energy_t2', ComponentKind::EnergyT2, 0.048669);
        $estimate = $calculator->calculateElectricityCost(0.0, 2050.50, 0.0, 0.0, 360, [
            // Le décompte publié fournit les tarifs et les montants HTVA.
            'vat_rate' => 0.0,
            'lines' => [
                self::tariffLine('supplier_subscription', ComponentKind::FixedAnnual, 50.00),
                $nightEnergy,
                self::tariffLine('green_energy', ComponentKind::PerKwh, 0.0150305),
                self::tariffLine('transport_t2', ComponentKind::PerKwhT2, 0.030373),
                self::tariffLine('distribution_t2', ComponentKind::PerKwhT2, 0.039946),
                self::tariffLine('metering', ComponentKind::FixedAnnual, 15.44),
                self::tariffLine('energy_contribution', ComponentKind::PerKwh, 0.0019088),
                self::tariffLine('federal_contribution', ComponentKind::PerKwh, 0.0030773),
                self::tariffLine('regional_contribution', ComponentKind::PerKwh, 0.0007500),
            ],
        ]);
        $nightAtBilledQuantity = $calculator->calculateElectricityCost(0.0, 2051.0, 0.0, 0.0, 360, [
            'vat_rate' => 0.0,
            'lines' => [$nightEnergy],
        ]);

        $roundedLines = array_map(
            static fn (float $amount): float => round($amount, 2),
            array_column($estimate['lines'], 'amount', 'key'),
        );
        $billedHtva = 351.14;
        $sumOfRoundedLines = round(array_sum($roundedLines), 2);
        $lineRoundingGap = round($sumOfRoundedLines - $estimate['htva'], 2);
        $nightQuantityGap = round($nightAtBilledQuantity['htva'] - $roundedLines['energy_t2'], 2);

        self::assertSame(351.11, $estimate['htva']);
        self::assertSame(351.12, $sumOfRoundedLines);
        self::assertSame(99.80, $roundedLines['energy_t2']);
        self::assertSame(99.82, $nightAtBilledQuantity['htva']);
        self::assertSame(0.01, $lineRoundingGap);
        self::assertSame(0.02, $nightQuantityGap);
        self::assertSame(0.03, round($billedHtva - $estimate['htva'], 2));
        self::assertSame($billedHtva, round($sumOfRoundedLines + $nightQuantityGap, 2));
    }

    public function testFrenchEnergyOmbudsmanInvoiceLeavesAFourCentGapInOffPeakEnergy(): void
    {
        // Seuls les postes variables sont comparés, avec les tarifs publiés TTC.
        $estimate = (new TariffCalculatorService())->calculateElectricityCost(5043.0, 3959.0, 0.0, 0.0, 365, [
            'vat_rate' => 0.0,
            'lines' => [
                self::tariffLine('energy_t1', ComponentKind::EnergyT1, 0.1405),
                self::tariffLine('energy_t2', ComponentKind::EnergyT2, 0.1109),
            ],
        ]);

        $lineAmounts = array_column($estimate['lines'], 'amount', 'key');
        $billedPeakTtc = 708.54;
        $billedOffPeakTtc = 439.09;

        self::assertSame(1147.59, $estimate['total']);
        self::assertSame($billedPeakTtc, round($lineAmounts['energy_t1'], 2));
        self::assertSame(439.05, round($lineAmounts['energy_t2'], 2));
        self::assertSame(0.04, round($billedOffPeakTtc - $lineAmounts['energy_t2'], 2));
        self::assertSame(0.04, round($billedPeakTtc + $billedOffPeakTtc - $estimate['total'], 2));
    }

    /** @return array{key: string, kind: string, amount: float, label: null} */
    private static function tariffLine(string $key, ComponentKind $kind, float $amount): array
    {
        return ['key' => $key, 'kind' => $kind->value, 'amount' => $amount, 'label' => null];
    }

    private function grid(
        int $id,
        string $from,
        ?string $to,
        string $mode,
        float $vatRate,
        float $rate = 0.20,
    ): TariffGrid {
        return new TariffGrid(
            id: $id,
            energyType: 'electricity',
            name: 'Contrat ' . $id,
            validFrom: new DateTimeImmutable($from),
            validTo: $to === null ? null : new DateTimeImmutable($to),
            lines: ['energy_flat' => new TariffLine('energy_flat', $rate, ComponentKind::EnergyFlat)],
            vatRate: $vatRate,
            pricingMode: $mode,
        );
    }

    /** @param list<array{hour: string, import_kwh: float}> $hourly */
    private function readings(float $kwh, array $hourly = []): FakeLegacyDailyRepository
    {
        return new FakeLegacyDailyRepository(
            monthlyDeltasForMonth: [
                'from' => self::START,
                'to' => self::END,
                'prelev_jour' => $kwh,
                'prelev_nuit' => 0.0,
                'injec_jour' => 0.0,
                'injec_nuit' => 0.0,
                'solar' => 0.0,
            ],
            hourlyImportDeltas: $hourly,
        );
    }

    /**
     * @param list<TariffGrid> $grids
     * @param array<string, float> $spotPrices
     */
    private function service(
        FakeLegacyDailyRepository $readings,
        array $grids,
        array $spotPrices = [],
    ): CostCalculationService {
        $tariffs = new FakeTariffRepository();
        $tariffs->gridsBetween = $grids;

        return new CostCalculationService(
            legacyRepo: $readings,
            tariffRepo: $tariffs,
            gasRepo: new FakeGasReadingRepository(),
            calculator: new TariffCalculatorService(),
            dynamicPriceRepo: new FakeDynamicPriceRepository(hourlyPricesByHour: $spotPrices),
            dynamicEnabled: true,
            tariffTimezone: 'UTC',
        );
    }

    /** @param array<string, mixed> $cost */
    private function assertAmounts(array $cost, float $ttc, float $htva, float $vat, ?float $vatRate): void
    {
        self::assertSame($ttc, $cost['total'], 'TTC');
        self::assertSame($htva, $cost['htva'], 'HTVA');
        self::assertSame($vat, $cost['vat_included'], 'TVA');
        self::assertSame($vatRate, $cost['vat_rate'], 'Taux de TVA unique');
    }
}
