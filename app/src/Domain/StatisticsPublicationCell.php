<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class StatisticsPublicationCell
{
    /** @param array<string, int|float|string> $payload */
    public function __construct(
        public string $key,
        public string $group,
        public string $kind,
        public array $payload,
    ) {
    }
}
