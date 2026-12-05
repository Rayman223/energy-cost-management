<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Service\DynamicPriceBackfill;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DynamicPriceBackfillTest extends TestCase
{
    private const ZONE = '--zone=10YBE----------2';
    private const FROM = '--from=2026-11-01';
    private const TO = '--to=2026-12-01';

    public function testFiltersCompleteMarketDaysToTheUtcWindow(): void
    {
        $backfill = DynamicPriceBackfill::fromArguments([self::FROM, self::TO, self::ZONE]);
        $prices = array_map(
            static fn (string $start): array => [
                'period_start' => new DateTimeImmutable($start),
                'resolution_min' => 15,
                'price_eur_kwh' => 0.1,
            ],
            ['2026-10-31T23:45Z', '2026-11-01T01:00+01:00', '2026-11-30T23:45Z', '2026-12-01T00:00Z'],
        );

        self::assertSame('10YBE----------2', $backfill->zone);
        self::assertSame('2026-11-01T00:00:00+00:00', $backfill->from->format(DATE_ATOM));
        self::assertSame('2026-12-01T00:00:00+00:00', $backfill->to->format(DATE_ATOM));
        self::assertSame([$prices[1], $prices[2]], array_values($backfill->filterPrices($prices)));
        self::assertSame([], $backfill->filterPrices([$prices[0], $prices[3]]));
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidArguments')]
    public function testRejectsInvalidBackfillArguments(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        DynamicPriceBackfill::fromArguments($arguments);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidArguments(): iterable
    {
        yield 'missing end' => [[self::FROM, self::ZONE]];
        yield 'missing zone' => [[self::FROM, self::TO]];
        yield 'duplicate end' => [[self::FROM, self::TO, self::TO, self::ZONE]];
        yield 'unknown option' => [[self::FROM, self::TO, self::ZONE, '--dry-run']];
        yield 'invalid date' => [[self::FROM, '--to=2026-11-31', self::ZONE]];
        yield 'non-canonical date' => [[self::FROM, '--to=2026-12-1', self::ZONE]];
        yield 'empty window' => [[self::FROM, '--to=2026-11-01', self::ZONE]];
        yield 'reversed window' => [[self::FROM, '--to=2026-10-01', self::ZONE]];
    }
}
