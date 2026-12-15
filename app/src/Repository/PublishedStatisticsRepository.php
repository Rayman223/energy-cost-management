<?php

declare(strict_types=1);

namespace App\Repository;

use App\Domain\StatisticsPublicationPeriod;
use App\Repository\Contract\StatisticsRepositoryInterface;
use DateTimeImmutable;

/** Lecteur des seules versions déjà publiées. Les comparaisons privées réutilisent ces valeurs. */
final class PublishedStatisticsRepository implements StatisticsRepositoryInterface
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $current = [];

    /** @var array<string, array<string, float>> */
    private array $electricityHistory = [];

    public readonly StatisticsPublicationPeriod $period;
    public readonly ?string $publishedAt;
    public readonly bool $hasWithdrawals;

    public function __construct(
        StatisticsPublicationRepository $publications,
        private readonly StatisticsRepository $source,
        DateTimeImmutable $now,
    ) {
        $this->period = StatisticsPublicationPeriod::forDate($now);
        $month = $this->period->from->format('Y-m-d');
        $publishedAt = null;
        $hasWithdrawals = false;

        foreach ($publications->read($this->period->from, $now) as $row) {
            $current = $row['month_start'] === $month;
            if ($current) {
                $publishedAt = (string) $row['published_at'];
            }
            if ($row['kind'] === null) {
                continue;
            }
            if ($row['payload'] === null) {
                $hasWithdrawals = $hasWithdrawals || $current;
                continue;
            }
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);
            $kind = (string) $row['kind'];
            if ($current) {
                $this->current[$kind][] = $payload;
            }
            if ($kind === 'electricity') {
                $this->electricityHistory[(string) $payload['bucket']][substr((string) $row['month_start'], 0, 7)]
                    = (float) $payload['value'];
            }
        }

        $this->publishedAt = $publishedAt;
        $this->hasWithdrawals = $hasWithdrawals;
    }

    public function unitRateByCountry(): array
    {
        return array_map(static fn (array $row): array => [
            'bucket' => (string) $row['bucket'],
            'currency' => (string) $row['currency'],
            'households' => (int) $row['households'],
            'ttc_per_kwh' => (float) $row['ttc_per_kwh'],
            'htva_per_kwh' => (float) $row['htva_per_kwh'],
            'fixed_year_ttc' => (float) $row['fixed_year_ttc'],
        ], $this->current['prices'] ?? []);
    }

    public function unitRateByCountryAndCategory(): array
    {
        return array_map(static fn (array $row): array => [
            'bucket' => (string) $row['bucket'],
            'currency' => (string) $row['currency'],
            'category' => (string) $row['category'],
            'households' => (int) $row['households'],
            'ttc_per_kwh' => (float) $row['ttc_per_kwh'],
        ], $this->current['categories'] ?? []);
    }

    public function electricityUsageByCountry(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->usage('electricity');
    }

    public function utilityUsageByCountry(string $energyType, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->usage($energyType);
    }

    /** @return list<array{bucket: string, households: int, value: float}> */
    private function usage(string $kind): array
    {
        return array_map(static fn (array $row): array => [
            'bucket' => (string) $row['bucket'],
            'households' => (int) $row['households'],
            'value' => (float) $row['value'],
        ], $this->current[$kind] ?? []);
    }

    public function pricingModeByCountry(): array
    {
        $buckets = [];
        foreach ($this->current['mix'] ?? [] as $row) {
            $buckets[(string) $row['bucket']][(string) $row['mode']] = (int) $row['households'];
        }
        $out = [];
        foreach ($buckets as $country => $counts) {
            if (isset($counts['fixed'], $counts['dynamic'])) {
                $out[] = ['bucket' => $country, 'fixed' => $counts['fixed'], 'dynamic' => $counts['dynamic']];
            }
        }
        return $out;
    }

    public function coverage(): array
    {
        if ($this->hasWithdrawals) {
            return ['households' => 0, 'countries' => 0];
        }

        // Les métriques se recouvrent. Le plus grand effectif publié fournit
        // une borne basse, y compris si certains foyers ont plusieurs énergies.
        $countries = [];
        $households = 0;
        foreach (['prices', 'electricity', 'gas', 'water', 'mix'] as $kind) {
            $count = 0;
            foreach ($this->current[$kind] ?? [] as $row) {
                $countries[(string) $row['bucket']] = true;
                $count += (int) $row['households'];
            }
            $households = max($households, $count);
        }
        return ['households' => $households, 'countries' => count($countries)];
    }

    public function spotPriceByZone(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->source->spotPriceByZone($from, $to);
    }

    public function householdMonthlySeries(int $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->source->householdMonthlyObservations($userId, $from, $to);
    }

    /** @return array<string, float> */
    public function householdAnnualSeries(int $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->source->householdMonthlySeries($userId, $from, $to);
    }

    public function countryMonthlySeries(string $country, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $start = $from->format('Y-m');
        $end = $to->format('Y-m');
        return array_filter(
            $this->electricityHistory[$country] ?? [],
            static fn (string $month): bool => $month >= $start && $month < $end,
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function usageRankInCountry(string $country, float $value, DateTimeImmutable $from, DateTimeImmutable $to): ?array
    {
        return null;
    }

    public function rateRankInCountry(string $country, float $rate): ?array
    {
        return null;
    }
}
