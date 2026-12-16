<?php

declare(strict_types=1);

namespace App\Repository;

use App\Repository\Contract\DynamicPriceRepositoryInterface;
use App\Support\Dates;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Accès à la table `dynamic_prices` : prix day-ahead du marché spot.
 *
 * Les prix sont stockés en €/kWh HTVA (brut marché) ; la marge fournisseur et
 * la TVA sont appliquées au moment du calcul du coût, pas au stockage.
 */
final class DynamicPriceRepository implements DynamicPriceRepositoryInterface
{
    /** Zone de marché ENTSO-E par défaut (Belgique). */
    public const DEFAULT_ZONE = '10YBE----------2';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $biddingZone = self::DEFAULT_ZONE,
    ) {
    }

    /** @return list<string> */
    public function monitoredZones(): array
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT bidding_zone FROM user_profiles WHERE bidding_zone IS NOT NULL AND bidding_zone <> ''"
        );
        if ($stmt === false) {
            return [$this->biddingZone];
        }
        /** @var list<string> $profileZones */
        $profileZones = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_unique([$this->biddingZone, ...$profileZones]));
    }

    /**
     * Intervalles qui recouvrent la fenêtre, triés par début UTC.
     *
     * @return list<array{period_start: string, period_end: string}>
     */
    public function coveredPeriods(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT period_start, period_end
             FROM dynamic_prices
             WHERE energy_type = 'electricity'
               AND bidding_zone = :zone
               AND resolution_min IN (15, 30, 60)
               AND period_start >= :earliest
               AND period_start < :until
               AND period_end > :since
             ORDER BY period_start"
        );
        $stmt->execute([
            'zone' => $this->biddingZone,
            'earliest' => Dates::toDbString($from->setTimezone(Dates::utc())->modify('-60 minutes')),
            'until' => Dates::toDbString($to),
            'since' => Dates::toDbString($from),
        ]);
        /** @var list<array{period_start: string, period_end: string}> $periods */
        $periods = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $periods;
    }

    /**
     * Insère / met à jour une série de prix pour la zone du repository. La clé
     * unique (energy_type, bidding_zone, resolution_min, period_start) garantit
     * l'idempotence — et permet de conserver côte à côte le prix horaire natif
     * (60 min) et les points 15 min : ré-exécuter le cron écrase proprement.
     *
     * Pour chaque horodatage écrit, les éventuelles lignes d'une AUTRE résolution
     * au même horodatage sont supprimées : la source ne publie qu'une résolution
     * par période, donc un basculement de résolution (rollout MTU 15 min) ne doit
     * pas laisser traîner d'anciennes lignes 60 min que getHourlyPrices servirait
     * comme prix « natif » périmé, ni créer un mélange de résolutions qui priverait
     * certaines heures du repli moyenne.
     *
     * @param array<int, array{period_start: DateTimeImmutable, resolution_min: int, price_eur_kwh: float}> $prices
     * @return int Nombre de lignes traitées.
     */
    public function upsertPrices(array $prices, string $source): int
    {
        if ($prices === []) {
            return 0;
        }

        $sql = <<<'SQL'
            INSERT INTO dynamic_prices
                (energy_type, bidding_zone, period_start, period_end, resolution_min, price_eur_kwh, source)
            VALUES
                ('electricity', :zone, :period_start, :period_end, :resolution_min, :price_eur_kwh, :source)
            ON DUPLICATE KEY UPDATE
                period_end     = VALUES(period_end),
                resolution_min = VALUES(resolution_min),
                price_eur_kwh  = VALUES(price_eur_kwh),
                source         = VALUES(source),
                fetched_at     = CURRENT_TIMESTAMP
        SQL;

        $deleteOtherResolution = <<<'SQL'
            DELETE FROM dynamic_prices
            WHERE energy_type = 'electricity'
              AND bidding_zone = :zone
              AND period_start = :period_start
              AND resolution_min <> :resolution_min
        SQL;

        $stmt       = $this->pdo->prepare($sql);
        $deleteStmt = $this->pdo->prepare($deleteOtherResolution);
        $this->pdo->beginTransaction();

        try {
            foreach ($prices as $price) {
                $start = $price['period_start'];
                $end   = $start->modify(sprintf('+%d minutes', $price['resolution_min']));

                // Purge d'abord toute ligne d'une autre résolution au même horodatage.
                $deleteStmt->execute([
                    'zone'           => $this->biddingZone,
                    'period_start'   => Dates::toDbString($start),
                    'resolution_min' => $price['resolution_min'],
                ]);

                $stmt->execute([
                    'zone'           => $this->biddingZone,
                    'period_start'   => Dates::toDbString($start),
                    'period_end'     => Dates::toDbString($end),
                    'resolution_min' => $price['resolution_min'],
                    'price_eur_kwh'  => $price['price_eur_kwh'],
                    'source'         => $source,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return count($prices);
    }

    /**
     * Prix horaire NATIF €/kWh (HTVA) sur [$from, $to[ : uniquement les points
     * resolution_min = 60 (PT60M), sans agrégation. Map vide si aucune série
     * horaire native pour la zone/période (l'appelant se rabat alors sur la
     * moyenne des 15 min via getAveragePriceByHour()).
     *
     * @return array<string, float> Map 'Y-m-d H:00:00' => prix €/kWh HTVA.
     */
    public function getHourlyPrices(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DATE_FORMAT(period_start, '%Y-%m-%d %H:00:00') AS hour,
                    price_eur_kwh AS price
             FROM dynamic_prices
             WHERE energy_type = 'electricity'
               AND bidding_zone = :zone
               AND resolution_min = 60
               AND period_start >= :from
               AND period_start <  :to
             ORDER BY period_start"
        );
        $stmt->execute([
            'zone' => $this->biddingZone,
            'from' => Dates::toDbString($from),
            'to'   => Dates::toDbString($to),
        ]);

        $map = [];
        /** @var array<int, array{hour: string, price: string}> $rows */
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $map[$row['hour']] = (float) $row['price'];
        }

        return $map;
    }

    /**
     * Prix NATIF au quart d'heure €/kWh (HTVA) sur [$from, $to[ : uniquement les
     * points resolution_min = 15 (PT15M), sans agrégation. Map vide si la zone ne
     * publie pas de série 15 min sur la période — l'appelant se rabat alors sur
     * l'horaire ({@see getHourlyPrices()}), pas sur une interpolation.
     *
     * @return array<string, float> Map 'Y-m-d H:i:00' => prix €/kWh HTVA.
     */
    public function getQuarterPrices(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DATE_FORMAT(period_start, '%Y-%m-%d %H:%i:00') AS quarter,
                    price_eur_kwh AS price
             FROM dynamic_prices
             WHERE energy_type = 'electricity'
               AND bidding_zone = :zone
               AND resolution_min = 15
               AND period_start >= :from
               AND period_start <  :to
             ORDER BY period_start"
        );
        $stmt->execute([
            'zone' => $this->biddingZone,
            'from' => Dates::toDbString($from),
            'to'   => Dates::toDbString($to),
        ]);

        $map = [];
        /** @var array<int, array{quarter: string, price: string}> $rows */
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $map[$row['quarter']] = (float) $row['price'];
        }

        return $map;
    }

    /**
     * Prix moyen €/kWh (HTVA) par heure sur [$from, $to[, pour la zone du repository.
     *
     * @return array<string, float> Map 'Y-m-d H:00:00' => prix moyen €/kWh HTVA.
     */
    public function getAveragePriceByHour(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DATE_FORMAT(period_start, '%Y-%m-%d %H:00:00') AS hour,
                    AVG(price_eur_kwh) AS avg_price
             FROM dynamic_prices
             WHERE energy_type = 'electricity'
               AND bidding_zone = :zone
               AND period_start >= :from
               AND period_start <  :to
             GROUP BY hour
             ORDER BY hour"
        );
        $stmt->execute([
            'zone' => $this->biddingZone,
            'from' => Dates::toDbString($from),
            'to'   => Dates::toDbString($to),
        ]);

        $map = [];
        /** @var array<int, array{hour: string, avg_price: string}> $rows */
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $map[$row['hour']] = (float) $row['avg_price'];
        }

        return $map;
    }

    public function latestPeriodEnd(): ?DateTimeImmutable
    {
        $stmt = $this->pdo->prepare('SELECT MAX(period_end) FROM dynamic_prices WHERE bidding_zone = :zone');
        $stmt->execute(['zone' => $this->biddingZone]);
        $value = $stmt->fetchColumn();

        // period_end est stocké en UTC : on l'interprète explicitement en UTC.
        return is_string($value) ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }
}
