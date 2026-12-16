<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\UserProfile;
use App\Repository\ElectricityReadingRepository;
use App\Repository\StatisticsPublicationRepository;
use App\Repository\StatisticsRepository;
use App\Repository\TariffRepository;
use App\Repository\UserRepository;
use App\Repository\UtilityReadingRepository;
use App\Service\AccountEraser;
use App\Service\StatisticsPublisher;
use App\Service\StatisticsService;
use DateTimeImmutable;
use PDOException;

final class StatisticsPublicationDbTest extends DatabaseTestCase
{
    private const ISSUER = 'https://publication-168.test';
    private ?string $firstMonth = null;
    private StatisticsPublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->pdo();
        $this->firstMonth = (string) $pdo->query('SELECT first_month FROM statistics_publication_start WHERE id = 1')->fetchColumn();
        $pdo->exec("UPDATE statistics_publication_start SET first_month = '2027-01-01' WHERE id = 1");
        $this->publisher = new StatisticsPublisher(new StatisticsRepository($pdo), new StatisticsPublicationRepository($pdo));
    }

    protected function clean(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('DELETE FROM statistics_publications');
        $pdo->prepare('DELETE FROM tariff_grids WHERE user_id IN (SELECT id FROM users WHERE oidc_iss = ?)')
            ->execute([self::ISSUER]);
        $pdo->prepare('DELETE FROM users WHERE oidc_iss = ?')->execute([self::ISSUER]);
        if ($this->firstMonth !== null) {
            $pdo->prepare('UPDATE statistics_publication_start SET first_month = ? WHERE id = 1')
                ->execute([$this->firstMonth]);
        }
    }

    public function testPublicationUsesClosedUtcMonthAndCannotBeRewritten(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $id = $this->household('BE');
            $this->grid($id, 0.30);
            $this->readings($id, '2027-01', 120.0);
            foreach (['gas', 'water'] as $energy) {
                $utility = new UtilityReadingRepository($this->pdo(), $id, $energy);
                $utility->save(new DateTimeImmutable('2027-01-01 00:00:00Z'), 100.0);
                $utility->save(new DateTimeImmutable('2027-01-31 23:59:59Z'), 120.0);
            }
        }
        // Un pays sous le seuil reste indisponible même avec données valides.
        $this->grid($this->household('FR'), 0.25);

        self::assertFalse($this->publisher->publish(new DateTimeImmutable('2027-01-05 00:00:00Z')));
        self::assertFalse($this->publisher->publish(new DateTimeImmutable('2027-02-05 00:59:59+01:00')));
        self::assertSame([], $this->statistics('2027-02-04 23:59:59Z')->publishedCountries());
        self::assertTrue($this->publisher->publish(new DateTimeImmutable('2027-02-05 01:00:07+01:00')));

        $stats = $this->statistics('2027-02-05 00:00:08Z');
        $overview = $stats->publicOverview();
        self::assertSame(['BE'], $stats->publishedCountries());
        self::assertSame(['households' => 5, 'countries' => 1], $stats->coverage());
        self::assertSame('2027-01-01', $overview['window']['from']);
        self::assertSame('2027-01-31', $overview['window']['to']);
        self::assertSame('2027-02-05 00:00:07', $overview['window']['published_at']);
        self::assertSame(0.30, $overview['prices'][0]['ttc_per_kwh']);
        self::assertSame(120.0, $overview['electricity'][0]['value']);
        self::assertSame(20.0, $overview['gas'][0]['value']);
        self::assertSame(20.0, $overview['water'][0]['value']);

        $this->pdo()->prepare(
            'UPDATE tariff_grid_lines l JOIN tariff_grids g ON g.id = l.tariff_grid_id
             JOIN users u ON u.id = g.user_id SET l.amount_per_kwh = 0.99 WHERE u.oidc_iss = ?'
        )->execute([self::ISSUER]);
        (new ElectricityReadingRepository($this->pdo(), $id))
            ->insertIndexes(new DateTimeImmutable('2027-01-31 23:59:59Z'), ['import_t1' => 1700.0], replace: true);
        self::assertFalse($this->publisher->publish(new DateTimeImmutable('2027-02-05 00:00:45Z')));
        self::assertFalse($this->publisher->publish(new DateTimeImmutable('2027-02-06 00:00:00Z')));
        self::assertSame($overview, $this->statistics('2027-02-10 12:00:00Z')->publicOverview());
        self::assertSame([], $this->statistics('2027-03-05 00:01:00Z')->publishedCountries());
    }

    public function testCountryAndCurrencyCaseDoNotSplitThePublicationCohort(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $id = $this->household($i < 2 ? 'be' : 'BE');
            $this->grid($id, 0.30, currency: $i < 2 ? 'eur' : 'EUR');
        }

        self::assertTrue($this->publish('2027-02'));
        $stats = $this->statistics('2027-02-05 08:00:00Z');
        $price = $stats->publicOverview()['prices'][0];
        self::assertSame('BE', $price['country']);
        self::assertSame('EUR', $price['currency']);
        self::assertSame(5, $price['households']);
        self::assertSame(0.30, $this->comparison($stats, $id, 'be')['country_rate']);
    }

    public function testPersonalChartKeepsOneReadingPerMonthAndOmitsIncomparableDeltas(): void
    {
        $personal = $this->household('BE');
        $repo = new ElectricityReadingRepository($this->pdo(), $personal);
        $repo->insertIndexes(new DateTimeImmutable('2027-01-05 00:00:00Z'), ['import_t1' => 1000.0]);
        $repo->insertIndexes(new DateTimeImmutable('2027-02-05 00:00:00Z'), ['import_t1' => 1100.0]);
        $repo->insertIndexes(new DateTimeImmutable('2027-03-05 00:00:00Z'), ['import_t1' => 1230.0]);

        for ($i = 0; $i < 5; $i++) {
            $this->readings($this->household('BE'), '2027-02', 120.0);
        }

        self::assertTrue($this->publish('2027-03'));
        $stats = $this->statistics('2027-03-05 08:00:00Z');
        $points = $this->comparison($stats, $personal, 'BE')['monthly'];
        self::assertSame([null, 100.0, 130.0], array_column($points, 'mine'));
        self::assertSame([null, 120.0, null], array_column($points, 'average'));
        self::assertSame([null, null, null], array_column($points, 'delta_pct'));
    }

    public function testCohortUsesLastPublishedMonthAfterAnUnavailablePoint(): void
    {
        $users = [];
        for ($i = 0; $i < 11; $i++) {
            $users[] = $this->household('BE');
        }

        foreach (array_slice($users, 0, 6) as $id) {
            $this->readings($id, '2027-01', 100.0);
        }
        self::assertTrue($this->publish('2027-02'));
        // Un entrant et un sortant. L’effectif est identique.
        foreach (array_slice($users, 1, 6) as $id) {
            $this->readings($id, '2027-02', 200.0);
        }
        self::assertTrue($this->publish('2027-03'));
        self::assertSame([], $this->statistics('2027-03-05 03:00:00Z')->publicOverview()['electricity']);

        // Cinq nouveaux et cinq sortants par rapport à la dernière valeur publiée.
        foreach ([$users[0], ...array_slice($users, 6)] as $id) {
            $this->readings($id, '2027-03', 300.0);
        }
        self::assertTrue($this->publish('2027-04'));
        $stats = $this->statistics('2027-04-05 03:00:00Z');
        self::assertSame(300.0, $stats->publicOverview()['electricity'][0]['value']);
        self::assertSame(
            [100.0, null, 300.0],
            array_column($this->comparison($stats, $users[0], 'BE')['monthly'], 'average'),
        );
    }

    public function testWithdrawalHidesDependentCellsAndNeverRestoresOldMonths(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $be[] = $id = $this->household('BE');
            $this->grid($id, 0.30);
            $this->readings($id, '2027-01', 120.0);
            $this->readings($id, '2027-02', 130.0);
        }
        for ($i = 0; $i < 5; $i++) {
            $fr[] = $id = $this->household('FR');
            $this->grid($id, 0.20);
            $this->readings($id, '2027-01', 210.0);
            $this->readings($id, '2027-02', 230.0);
        }
        self::assertTrue($this->publish('2027-02'));
        self::assertTrue($this->publish('2027-03'));
        $before = $this->statistics('2027-03-10 12:00:00Z');
        $myBefore = $this->comparison($before, $be[0], 'BE');
        self::assertSame(['BE', 'FR'], $before->publishedCountries());
        self::assertSame(0.30, $myBefore['country_rate']);
        self::assertSame(0.30, $myBefore['categories'][0]['average']);
        self::assertNull($myBefore['rate_percentile']);
        self::assertNull($myBefore['usage_percentile']);

        $this->setProfile($be[0], 'BE', true);
        $after = $this->statistics('2027-03-10 12:00:00Z');
        self::assertSame(['FR'], $after->publishedCountries());
        self::assertSame(['households' => 0, 'countries' => 0], $after->coverage());
        self::assertFalse($after->overallSummary()['has_data']);
        self::assertSame([210.0, 230.0, null], array_column($this->comparison($after, $fr[0], 'FR')['monthly'], 'average'));
        $myAfter = $this->comparison($after, $be[0], 'BE');
        self::assertNull($myAfter['country_rate']);
        self::assertSame([], $myAfter['categories']);
        self::assertSame([null, null, null], array_column($myAfter['monthly'], 'average'));
        self::assertSame(array_column($myBefore['monthly'], 'mine'), array_column($myAfter['monthly'], 'mine'));

        self::assertTrue($this->publish('2027-04'));
        self::assertSame(['FR'], $this->statistics('2027-04-06 00:00:00Z')->publishedCountries());
        $this->setProfile($be[0], 'BE', false);
        self::assertSame(['FR'], $this->statistics('2027-04-06 00:00:00Z')->publishedCountries());

        self::assertTrue($this->publish('2027-05'));
        self::assertSame(['BE', 'FR'], $this->statistics('2027-05-06 00:00:00Z')->publishedCountries());
        self::assertSame(['FR'], $this->statistics('2027-03-10 12:00:00Z')->publishedCountries());
    }

    public function testSmallTariffComponentAndContractGroupSuppressTheirTotals(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $id = $this->household('BE');
            $this->grid($id, 0.30, $i < 4);
        }
        for ($i = 0; $i < 4; $i++) {
            $this->grid($this->household('BE'), 0.10, mode: 'dynamic_hourly');
        }

        self::assertTrue($this->publish('2027-02'));
        $stats = $this->statistics('2027-02-05 08:00:00Z');
        self::assertSame([], $stats->publicOverview()['prices']);
        self::assertSame([], $stats->publicOverview()['mix']);
        self::assertSame([], $this->comparison($stats, $id, 'BE')['categories']);

        $dynamic = $this->household('BE');
        $this->grid($dynamic, 0.10, mode: 'dynamic_quarter');
        self::assertTrue($this->publish('2027-03'));
        $stats = $this->statistics('2027-03-05 08:00:00Z');
        self::assertSame(50.0, $stats->publicOverview()['mix'][0]['dynamic_pct']);
        (new AccountEraser($this->pdo()))->erase($dynamic);
        self::assertSame([], $this->statistics('2027-03-05 08:00:00Z')->publicOverview()['mix']);
        $subject = $this->pdo()->prepare('SELECT 1 FROM statistics_subjects WHERE user_id = ?');
        $subject->execute([$dynamic]);
        self::assertFalse($subject->fetchColumn());
    }

    public function testCurrencyIsChosenBeforePublicationAndNeverSwitchedWithinALot(): void
    {
        $euros = [];
        for ($i = 0; $i < 5; $i++) {
            $euros[] = $id = $this->household('BE');
            $this->grid($id, 0.30);
            $this->grid($this->household('BE'), 0.40, currency: 'GBP');
        }
        self::assertTrue($this->publish('2027-02'));
        self::assertSame('EUR', $this->statistics('2027-02-05 08:00:00Z')->publicOverview()['prices'][0]['currency']);

        $this->setProfile($euros[0], 'BE', true);
        self::assertSame([], $this->statistics('2027-02-06 08:00:00Z')->publicOverview()['prices']);
        self::assertTrue($this->publish('2027-03'));
        self::assertSame('GBP', $this->statistics('2027-03-05 08:00:00Z')->publicOverview()['prices'][0]['currency']);
    }

    public function testPublicationWaitsForTheTransactionThatRecordsAWithdrawal(): void
    {
        $households = [];
        for ($i = 0; $i < 5; $i++) {
            $households[] = $id = $this->household('BE');
            $this->grid($id, 0.30);
        }
        self::assertTrue($this->publish('2027-02'));

        $other = $this->connectToTestDatabase();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $publisher = new StatisticsPublisher(new StatisticsRepository($other), new StatisticsPublicationRepository($other));
        $slot = new DateTimeImmutable('2027-03-05 00:00:00Z');

        $this->pdo()->beginTransaction();
        try {
            $this->setProfile($households[0], 'BE', true);
            self::assertSame(['BE'], StatisticsService::published($other, new DateTimeImmutable('2027-02-20 10:00:00Z'))->publishedCountries());
            try {
                $publisher->publish($slot);
                self::fail('Le lot doit attendre la fin de la transaction de retrait.');
            } catch (PDOException $exception) {
                self::assertSame(1205, $exception->errorInfo[1]);
            }
            $this->pdo()->commit();
        } finally {
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }
        }

        self::assertSame([], $this->statistics('2027-02-20 10:00:00Z')->publishedCountries());
        self::assertTrue($publisher->publish($slot));
        self::assertSame([], $this->statistics('2027-03-05 10:00:00Z')->publishedCountries());
    }

    private function publish(string $month): bool
    {
        return $this->publisher->publish(new DateTimeImmutable($month . '-05 00:00:00Z'));
    }

    private function statistics(string $now): StatisticsService
    {
        return StatisticsService::published($this->pdo(), new DateTimeImmutable($now));
    }

    /** @return array<string, mixed> */
    private function comparison(StatisticsService $stats, int $id, string $country): array
    {
        $comparison = $stats->privateComparison(
            $id, $country, 'EUR', false, null, null,
            new DateTimeImmutable('2027-01-01 00:00:00Z'),
            new DateTimeImmutable('2027-04-01 00:00:00Z'),
        );
        self::assertNotNull($comparison);
        return $comparison;
    }

    private function household(string $country): int
    {
        $id = (new UserRepository($this->pdo()))->create(self::ISSUER, bin2hex(random_bytes(6)), 'test', 'Foyer fictif')->id;
        $this->setProfile($id, $country);
        return $id;
    }

    private function setProfile(int $id, string $country, bool $optedOut = false): void
    {
        (new UserRepository($this->pdo()))->updateProfile($id, new UserProfile(
            country: $country,
            timezone: 'UTC',
            currency: 'EUR',
            biddingZone: null,
            supplierMarkupPerKwh: 0.0,
            locale: 'fr',
            statsOptOut: $optedOut,
        ));
    }

    private function grid(int $id, float $rate, bool $withDistribution = false, string $mode = 'fixed', string $currency = 'EUR'): void
    {
        $lines = [['key' => 'energy', 'amount' => $rate, 'kind' => 'energy_flat', 'label' => null]];
        if ($withDistribution) {
            $lines[] = ['key' => 'network', 'amount' => 0.04, 'kind' => 'per_kwh', 'label' => null, 'category' => 'distribution'];
        }
        (new TariffRepository($this->pdo(), $id))->saveGrid(
            'electricity', 'Tarif fictif', new DateTimeImmutable('2027-01-01 00:00:00Z'), null, $lines, currency: $currency, pricingMode: $mode,
        );
    }

    private function readings(int $id, string $month, float $usage): void
    {
        $repo = new ElectricityReadingRepository($this->pdo(), $id);
        $start = new DateTimeImmutable($month . '-01 00:00:00Z');
        $index = 1000.0 * (int) $start->format('n');

        $repo->insertIndexes($start, ['import_t1' => $index]);
        $repo->insertIndexes($start->modify('+1 month -1 second'), ['import_t1' => $index + $usage]);
    }
}
