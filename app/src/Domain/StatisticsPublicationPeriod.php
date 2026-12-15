<?php

declare(strict_types=1);

namespace App\Domain;

use App\Support\Dates;
use DateTimeImmutable;

final readonly class StatisticsPublicationPeriod
{
    private function __construct(public DateTimeImmutable $from, public DateTimeImmutable $to)
    {
    }

    /** Mois du dernier créneau prévu, même si ce créneau a été manqué. */
    public static function forDate(DateTimeImmutable $now): self
    {
        $utc = $now->setTimezone(Dates::utc());
        $end = $utc->modify('first day of this month')->setTime(0, 0);
        if ((int) $utc->format('j') < 5) {
            $end = $end->modify('-1 month');
        }

        return new self($end->modify('-1 month'), $end);
    }

    public static function isPublicationSlot(DateTimeImmutable $now): bool
    {
        return $now->setTimezone(Dates::utc())->format('d H:i') === '05 00:00';
    }
}
