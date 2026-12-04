<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Dates;
use DateTimeImmutable;
use InvalidArgumentException;

final class DynamicPriceBackfill
{
    private function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly string $zone,
    ) {
    }

    /** @param list<string> $arguments */
    public static function fromArguments(array $arguments): self
    {
        $options = [];
        foreach ($arguments as $argument) {
            if (preg_match('/^--(from|to|zone)=(\S+)$/D', $argument, $matches) !== 1 || isset($options[$matches[1]])) {
                throw new InvalidArgumentException('Options attendues : --from=AAAA-MM-JJ --to=AAAA-MM-JJ --zone=EIC.');
            }
            $options[$matches[1]] = $matches[2];
        }

        if (!isset($options['from'], $options['to'], $options['zone'])) {
            throw new InvalidArgumentException('Le rattrapage exige --from, --to et --zone.');
        }

        $from = self::parseDate($options['from']);
        $to = self::parseDate($options['to']);
        if ($to <= $from) {
            throw new InvalidArgumentException('La date --to doit suivre la date --from.');
        }

        return new self($from, $to, $options['zone']);
    }

    private static function parseDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, Dates::utc());
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Les dates du rattrapage doivent être valides et au format AAAA-MM-JJ.');
        }

        return $date;
    }

    /**
     * ENTSO-E peut renvoyer une journée de marché entière aux bornes de la requête.
     *
     * @param array<int, array{period_start: DateTimeImmutable, resolution_min: int, price_eur_kwh: float}> $prices
     * @return array<int, array{period_start: DateTimeImmutable, resolution_min: int, price_eur_kwh: float}>
     */
    public function filterPrices(array $prices): array
    {
        return array_filter(
            $prices,
            fn (array $price): bool => $price['period_start'] >= $this->from && $price['period_start'] < $this->to,
        );
    }
}
