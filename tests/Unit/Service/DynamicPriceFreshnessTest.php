<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Service\DynamicPriceFreshness;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DynamicPriceFreshnessTest extends TestCase
{
    #[DataProvider('deliveryWindows')]
    public function testLatestDueDay(string $instant, string $start, string $end, int $hours): void
    {
        $now = new DateTimeImmutable($instant, new DateTimeZone('Europe/Brussels'));
        [$from, $to] = DynamicPriceFreshness::dueWindow($now);

        self::assertSame($start, $from->format(DATE_ATOM));
        self::assertSame($end, $to->format(DATE_ATOM));
        self::assertSame($hours * 3600, DynamicPriceFreshness::missingSeconds($from, $to, []));
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function deliveryWindows(): iterable
    {
        yield 'before deadline' => ['2026-12-16 18:44:59', '2026-12-15T23:00:00+00:00', '2026-12-16T23:00:00+00:00', 24];
        yield 'at deadline' => ['2026-12-16 18:45:00', '2026-12-16T23:00:00+00:00', '2026-12-17T23:00:00+00:00', 24];
        yield 'after midnight, same delivery day' => ['2026-12-17 00:45:00', '2026-12-16T23:00:00+00:00', '2026-12-17T23:00:00+00:00', 24];
        yield 'spring' => ['2026-03-28 18:45:00', '2026-03-28T23:00:00+00:00', '2026-03-29T22:00:00+00:00', 23];
        yield 'autumn' => ['2026-10-24 18:45:00', '2026-10-24T22:00:00+00:00', '2026-10-25T23:00:00+00:00', 25];
    }

    public function testOverlappingPricesDoNotMaskAGap(): void
    {
        $from = new DateTimeImmutable('2026-12-16T23:00:00Z');
        $to = new DateTimeImmutable('2026-12-17T01:00:00Z');
        $periods = [
            ['period_start' => '2026-12-16 22:30:00', 'period_end' => '2026-12-16 23:30:00'],
            ['period_start' => '2026-12-16 23:15:00', 'period_end' => '2026-12-16 23:30:00'],
            ['period_start' => '2026-12-17 00:00:00', 'period_end' => '2026-12-17 00:30:00'],
            ['period_start' => '2026-12-17 00:30:00', 'period_end' => '2026-12-17 01:30:00'],
        ];
        self::assertSame(1800, DynamicPriceFreshness::missingSeconds($from, $to, $periods));

        array_splice($periods, 2, 0, [['period_start' => '2026-12-16 23:30:00', 'period_end' => '2026-12-17 00:00:00']]);
        self::assertSame(0, DynamicPriceFreshness::missingSeconds($from, $to, $periods));
    }

    public function testUtcSchedulerUsesItsOwnDeadlineAndChecksTheMarketDay(): void
    {
        $beforeDeadline = new DateTimeImmutable('2026-07-14T18:44:59Z');
        [$from, $to] = DynamicPriceFreshness::dueWindow($beforeDeadline);
        self::assertSame('2026-07-13T22:00:00+00:00', $from->format(DATE_ATOM));
        self::assertSame('2026-07-14T22:00:00+00:00', $to->format(DATE_ATOM));

        [$from, $to] = DynamicPriceFreshness::dueWindow($beforeDeadline->modify('+1 second'));
        self::assertSame('2026-07-14T22:00:00+00:00', $from->format(DATE_ATOM));
        self::assertSame('2026-07-15T22:00:00+00:00', $to->format(DATE_ATOM));
    }
}
