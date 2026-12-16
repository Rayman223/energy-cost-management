<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Dates;
use DateTimeImmutable;

final class DynamicPriceFreshness
{
    public const CHECK_MINUTE = 45;
    public const DELIVERY_TIMEZONE = 'Europe/Brussels';
    private const DEADLINE_HOUR = 18;

    /**
     * La dernière journée de livraison dont l'échéance est passée.
     * L'échéance suit le fuseau de `$now` (scheduler), la livraison suit CET/CEST.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    public static function dueWindow(DateTimeImmutable $now): array
    {
        $day = $now >= $now->setTime(self::DEADLINE_HOUR, self::CHECK_MINUTE) ? $now->modify('+1 day') : $now;
        return [
            Dates::startOfDayIn($day->format('Y-m-d'), self::DELIVERY_TIMEZONE),
            Dates::startOfDayIn($day->modify('+1 day')->format('Y-m-d'), self::DELIVERY_TIMEZONE),
        ];
    }

    /** @param list<array{period_start: string, period_end: string}> $periods Triés par début. */
    public static function missingSeconds(DateTimeImmutable $from, DateTimeImmutable $to, array $periods): int
    {
        $cursor = $from->getTimestamp();
        $end = $to->getTimestamp();
        $missing = 0;
        foreach ($periods as $period) {
            $start = Dates::fromDbString($period['period_start'])->getTimestamp();
            $stop = min($end, Dates::fromDbString($period['period_end'])->getTimestamp());
            if ($stop <= max($cursor, $start)) {
                continue;
            }
            $missing += max(0, $start - $cursor);
            $cursor = $stop;
        }

        return $missing + ($end - $cursor);
    }
}
