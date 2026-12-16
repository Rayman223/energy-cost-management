<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\EuropeanCountries;
use App\Domain\StatisticsPublicationCell;
use App\Domain\StatisticsPublicationPeriod;
use App\Repository\Contract\StatisticsRepositoryInterface;
use App\Repository\StatisticsPublicationRepository;
use App\Repository\StatisticsRepository;
use DateTimeImmutable;

/**
 * @phpstan-type Candidate array{cell: StatisticsPublicationCell, users: list<int>}
 */
final readonly class StatisticsPublisher
{
    public function __construct(
        private StatisticsRepository $source,
        private StatisticsPublicationRepository $publications,
    ) {
    }

    /** Publie uniquement dans le créneau du mois. Un lot vide est aussi définitif. */
    public function publish(DateTimeImmutable $now): bool
    {
        if (!StatisticsPublicationPeriod::isPublicationSlot($now)) {
            return false;
        }
        $period = StatisticsPublicationPeriod::forDate($now);
        $month = $period->from->format('Y-m-d');

        return $this->publications->atomically(function () use ($period, $month, $now): bool {
            if ($month < $this->publications->lock() || $this->publications->hasPublicationAtOrAfter($month)) {
                return false;
            }

            $previous = $this->publications->previousCohorts();
            $subjects = $this->publications->subjects();
            $groups = $this->candidates($this->source->publicationSamples($period->from, $period->to));
            $published = [];
            foreach ($groups as $group) {
                if ($this->allowsGroup($group, $previous, $subjects)) {
                    array_push($published, ...array_values($group));
                }
            }

            $this->publications->insert($month, $now, $published, $subjects);
            return true;
        }, consistentSnapshot: true);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $samples
     * @return array<string, array<string, Candidate>>
     */
    private function candidates(array $samples): array
    {
        $groups = [];
        $currencies = self::rateCurrencies($samples['prices']);
        foreach ($samples as $kind => $rows) {
            $byCell = [];
            foreach ($rows as $row) {
                $country = (string) $row['country'];
                if (!EuropeanCountries::isValid($country)) {
                    continue;
                }

                $dimension = match ($kind) {
                    'usage' => (string) $row['energy'],
                    'categories' => (string) $row['category'],
                    'mix' => (string) $row['pricing_mode'],
                    default => $kind,
                };
                if (($kind === 'prices' || $kind === 'categories')
                    && (string) $row['currency'] !== ($currencies[$country] ?? null)) {
                    continue;
                }

                $byCell[$country][$dimension][(int) $row['user_id']] = $row;
            }

            foreach ($byCell as $country => $dimensions) {
                foreach ($dimensions as $dimension => $rows) {
                    $candidate = self::aggregate($kind, $country, $dimension, $rows);
                    $groups[$candidate['cell']->group][$dimension] = $candidate;
                }
            }
        }
        return $groups;
    }

    /**
     * Choix figé pour le lot, avant le contrôle de cohorte et tout masquage.
     *
     * @param list<array<string, mixed>> $prices
     * @return array<string, string>
     */
    private static function rateCurrencies(array $prices): array
    {
        $byCountry = [];
        foreach ($prices as $row) {
            $country = (string) $row['country'];
            $currency = (string) $row['currency'];
            $byCountry[$country][$currency] = ($byCountry[$country][$currency] ?? 0) + 1;
        }

        $chosen = [];
        $minimum = StatisticsRepositoryInterface::MIN_HOUSEHOLDS;
        foreach ($byCountry as $country => $counts) {
            $official = EuropeanCountries::currencyOf($country);
            if ($official !== null && ($counts[$official] ?? 0) >= $minimum) {
                $chosen[$country] = $official;
                continue;
            }

            // À effectif égal, l’ordre des devises fournit un choix reproductible.
            ksort($counts);
            arsort($counts);
            $largest = array_key_first($counts);
            if ($counts[$largest] >= $minimum) {
                $chosen[$country] = $largest;
            }
        }
        return $chosen;
    }

    /**
     * @param non-empty-array<int, array<string, mixed>> $rows
     * @return Candidate
     */
    private static function aggregate(string $kind, string $country, string $dimension, array $rows): array
    {
        $scope = match ($kind) {
            'prices', 'categories' => 'tariff:' . $country,
            'usage' => $dimension . ':' . $country,
            default => $kind . ':' . $country,
        };
        $count = count($rows);
        $payload = ['bucket' => $country, 'households' => $count];
        $mean = static fn (string $field): float => array_sum(array_map(
            static fn (array $row): float => (float) $row[$field], $rows,
        )) / $count;

        if ($kind === 'prices' || $kind === 'categories') {
            $payload['currency'] = (string) $rows[array_key_first($rows)]['currency'];
            // La devise de référence fait partie du périmètre historique.
            $scope .= ':' . $payload['currency'];
            $payload['ttc_per_kwh'] = round($mean('ttc_per_kwh'), 3);
            if ($kind === 'prices') {
                $payload['htva_per_kwh'] = round($mean('htva_per_kwh'), 3);
                $payload['fixed_year_ttc'] = round($mean('fixed_year_ttc'));
            } else {
                $payload['category'] = $dimension;
            }
        } elseif ($kind === 'usage') {
            $kind = $dimension;
            $payload['value'] = round($mean('value') / 10.0) * 10.0;
        } else {
            $payload['mode'] = $dimension;
        }

        return [
            'cell' => new StatisticsPublicationCell($scope . ':' . $dimension, $scope, $kind, $payload),
            'users' => array_keys($rows),
        ];
    }

    /**
     * Une ventilation est visible uniquement avec ses dépendances. Les postes
     * tarifaires et le total portent sur les mêmes foyers. Le mix a besoin de
     * deux cellules admissibles pour afficher la répartition des contrats.
     *
     * @param array<string, Candidate> $group
     * @param array<string, list<string>|null> $previous
     * @param array<int, string> $subjects
     */
    private function allowsGroup(array $group, array $previous, array $subjects): bool
    {
        foreach ($group as ['cell' => $cell, 'users' => $users]) {
            if (!array_key_exists($cell->key, $previous)) {
                $reference = [];
            } else {
                $reference = $previous[$cell->key];
                if ($reference === null) {
                    return false;
                }
            }

            $candidate = array_map(static fn (int $user): string => $subjects[$user] ?? 'new-' . $user, $users);
            if (!self::allowsCohort($candidate, $reference)) {
                return false;
            }
            if ($cell->kind === 'categories') {
                $total = $group['prices']['users'] ?? [];
                if (count($total) !== count($users) || array_diff($total, $users) !== []) {
                    return false;
                }
            }
            if ($cell->kind === 'mix' && (!isset($group['fixed']) || !isset($group['dynamic']))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $candidate
     * @param list<string> $previous
     */
    private static function allowsCohort(array $candidate, array $previous): bool
    {
        $minimum = StatisticsRepositoryInterface::MIN_HOUSEHOLDS;
        $entrants = count(array_diff($candidate, $previous));
        $exits = count(array_diff($previous, $candidate));

        return count($candidate) >= $minimum
            && ($entrants === 0 || $entrants >= $minimum)
            && ($exits === 0 || $exits >= $minimum);
    }
}
