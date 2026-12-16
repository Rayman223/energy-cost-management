<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repository\DynamicPriceRepository;
use App\Service\DynamicPriceBackfill;
use App\Service\DynamicPriceFreshness;
use DateTimeImmutable;

/**
 * Test d'intégration des lectures de `dynamic_prices` : la séparation des deux
 * résolutions natives (PT60M / PT15M) ne tient qu'au SQL — un `resolution_min`
 * oublié dans un WHERE ferait servir des points 15 min comme prix horaire, sans
 * qu'aucun test unitaire ne le voie. S'auto-skippe sans base de test
 * joignable.
 */
final class DynamicPriceRepositoryDbTest extends DatabaseTestCase
{
    private const ZONE = '10YBE----------2';

    protected function clean(): void
    {
        $this->pdo()->exec('DELETE FROM dynamic_prices');
    }

    private function repo(): DynamicPriceRepository
    {
        return new DynamicPriceRepository($this->pdo(), self::ZONE);
    }

    public function testCoverageIsScopedToTheZoneAndIncludesIntervalsOverlappingMidnight(): void
    {
        $repo = $this->repo();
        $other = new DynamicPriceRepository($this->pdo(), '10YNL----------L');
        $empty = new DynamicPriceRepository($this->pdo(), '10YFR-RTE------C');
        $price = static fn (string $start, int $resolution): array => [
            'period_start' => new DateTimeImmutable($start),
            'resolution_min' => $resolution,
            'price_eur_kwh' => 0.18,
        ];
        $from = new DateTimeImmutable('2026-12-16T23:00:00Z');
        $to = new DateTimeImmutable('2026-12-17T00:00:00Z');
        $repo->upsertPrices([
            $price('2026-12-16T22:15:00Z', 60),
            $price('2026-12-16T23:30:00Z', 30),
            $price('2026-12-17T00:00:00Z', 60),
        ], 'entsoe');
        $other->upsertPrices([$price('2026-12-16T23:00:00Z', 60)], 'entsoe');

        $periods = $repo->coveredPeriods($from, $to);
        self::assertCount(2, $periods);
        self::assertSame(900, DynamicPriceFreshness::missingSeconds($from, $to, $periods));
        self::assertSame(0, DynamicPriceFreshness::missingSeconds($from, $to, $other->coveredPeriods($from, $to)));
        self::assertSame([], $empty->coveredPeriods($from, $to));

        $repo->upsertPrices([$price('2026-12-16T23:15:00Z', 15)], 'entsoe');
        self::assertSame(0, DynamicPriceFreshness::missingSeconds($from, $to, $repo->coveredPeriods($from, $to)));
    }

    /**
     * Les deux résolutions coexistent pour la même heure (la clé unique inclut
     * `resolution_min`) et chaque lecture ne voit que la sienne : le prix horaire
     * natif d'ENTSO-E n'est pas la moyenne de ses quarts, les confondre fausserait
     * silencieusement les deux modes de tarification.
     */
    public function testQuarterAndHourlyPricesAreServedSeparately(): void
    {
        $repo = $this->repo();
        $repo->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 10:00:00'), 'resolution_min' => 60, 'price_eur_kwh' => 0.20],
        ], 'entsoe');
        $repo->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 11:00:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.10],
            ['period_start' => new DateTimeImmutable('2026-08-01 11:15:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.30],
            ['period_start' => new DateTimeImmutable('2026-08-01 11:30:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.40],
            ['period_start' => new DateTimeImmutable('2026-08-01 11:45:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.50],
        ], 'entsoe');

        $from = new DateTimeImmutable('2026-08-01 00:00:00');
        $to   = new DateTimeImmutable('2026-08-02 00:00:00');

        self::assertSame(['2026-08-01 10:00:00' => 0.20], $repo->getHourlyPrices($from, $to));
        self::assertSame([
            '2026-08-01 11:00:00' => 0.10,
            '2026-08-01 11:15:00' => 0.30,
            '2026-08-01 11:30:00' => 0.40,
            '2026-08-01 11:45:00' => 0.50,
        ], $repo->getQuarterPrices($from, $to));

        // La moyenne horaire, elle, agrège toutes résolutions confondues.
        self::assertEqualsWithDelta(0.325, $repo->getAveragePriceByHour($from, $to)['2026-08-01 11:00:00'], 0.0001);
    }

    /** Bornes [from, to[ : la borne haute est exclue, comme pour les prix horaires. */
    public function testQuarterPricesRespectHalfOpenRange(): void
    {
        $repo = $this->repo();
        $repo->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 09:45:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.11],
            ['period_start' => new DateTimeImmutable('2026-08-01 10:00:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.22],
        ], 'entsoe');

        $prices = $repo->getQuarterPrices(
            new DateTimeImmutable('2026-08-01 09:45:00'),
            new DateTimeImmutable('2026-08-01 10:00:00'),
        );

        self::assertSame(['2026-08-01 09:45:00' => 0.11], $prices);
    }

    /**
     * Bascule de résolution (rollout MTU 15 min) : écrire un point 15 min à un
     * horodatage déjà couvert par une ligne 60 min purge cette dernière. Sans quoi
     * `getHourlyPrices()` continuerait à servir un prix horaire périmé comme s'il
     * était le prix natif du moment.
     */
    public function testWritingAQuarterPointPurgesTheStaleHourlyRow(): void
    {
        $repo = $this->repo();
        $repo->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 10:00:00'), 'resolution_min' => 60, 'price_eur_kwh' => 0.20],
        ], 'entsoe');
        $repo->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 10:00:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.05],
        ], 'entsoe');

        $from = new DateTimeImmutable('2026-08-01 00:00:00');
        $to   = new DateTimeImmutable('2026-08-02 00:00:00');

        self::assertSame([], $repo->getHourlyPrices($from, $to));
        self::assertSame(['2026-08-01 10:00:00' => 0.05], $repo->getQuarterPrices($from, $to));
    }

    /** La lecture est scopée par zone de marché : une autre zone ne fuit pas. */
    public function testQuarterPricesAreScopedToTheBiddingZone(): void
    {
        $this->repo()->upsertPrices([
            ['period_start' => new DateTimeImmutable('2026-08-01 10:00:00'), 'resolution_min' => 15, 'price_eur_kwh' => 0.15],
        ], 'entsoe');

        $other = new DynamicPriceRepository($this->pdo(), '10YNL----------L');

        self::assertSame([], $other->getQuarterPrices(
            new DateTimeImmutable('2026-08-01 00:00:00'),
            new DateTimeImmutable('2026-08-02 00:00:00'),
        ));
    }

    public function testBackfillIsIdempotentAndScopedToTheRequestedZoneAndDates(): void
    {
        $backfill = DynamicPriceBackfill::fromArguments(['--from=2026-11-01', '--to=2026-12-01', '--zone=' . self::ZONE]);
        $other = new DynamicPriceRepository($this->pdo(), '10YNL----------L');
        $repo = $this->repo();
        $price = static fn (string $start, float $rate): array => [
            'period_start' => new DateTimeImmutable($start),
            'resolution_min' => 15,
            'price_eur_kwh' => $rate,
        ];
        $repo->upsertPrices([$price('2026-12-01T00:00Z', 0.50)], 'entsoe');
        $other->upsertPrices([$price('2026-11-01T00:00Z', 0.60)], 'entsoe');

        $returned = $backfill->filterPrices([
            $price('2026-10-31T23:45Z', 0.17),
            $price('2026-11-01T00:00Z', 0.21),
            $price('2026-11-30T23:45Z', 0.22),
            $price('2026-12-01T00:00Z', 0.23),
        ]);
        self::assertSame(2, $repo->upsertPrices($returned, 'entsoe'));
        self::assertSame(2, $repo->upsertPrices($returned, 'entsoe'));

        self::assertSame(4, (int) $this->pdo()->query('SELECT COUNT(*) FROM dynamic_prices')->fetchColumn());
        self::assertSame([
            '2026-11-01 00:00:00' => 0.21,
            '2026-11-30 23:45:00' => 0.22,
        ], $repo->getQuarterPrices($backfill->from, $backfill->to));
        self::assertSame(['2026-11-01 00:00:00' => 0.60], $other->getQuarterPrices($backfill->from, $backfill->to));
        self::assertSame(['2026-12-01 00:00:00' => 0.50], $repo->getQuarterPrices($backfill->to, $backfill->to->modify('+1 day')));
    }
}
