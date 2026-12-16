<?php

declare(strict_types=1);

use App\Repository\ElectricityReadingRepository;
use App\Repository\StatisticsPublicationRepository;
use App\Repository\StatisticsRepository;
use App\Repository\TariffRepository;
use App\Repository\UtilityReadingRepository;
use App\Service\CostCalculationService;
use App\Service\StatisticsPublisher;
use App\Service\StatisticsService;
use App\Service\TariffCalculatorService;

const BENCHMARK_FROM = '2025-12-01';
const BENCHMARK_TO = '2026-12-01';
const BENCHMARK_INSTALLATION = '2026-10-01 00:00:00';
const BENCHMARK_PUBLICATION = '2026-12-05 00:00:00';
const BENCHMARK_REPETITIONS = 5;

/**
 * @param list<string> $arguments
 * @return array<string, string>
 */
function benchmarkOptions(array $arguments): array
{
    $options = [];
    for ($index = 1; $index < count($arguments); $index++) {
        [$name, $value] = array_pad(explode('=', $arguments[$index], 2), 2, null);
        if ($name === '--help' && $value === null) {
            $value = '';
        } elseif (in_array($name, ['--socket', '--user', '--scenario', '--checkout'], true)) {
            $next = $arguments[$index + 1] ?? '';
            if ($value === null && $next !== '' && !str_starts_with($next, '--')) {
                $value = $arguments[++$index];
            }
            if ($value === null || $value === '') {
                throw new InvalidArgumentException("Expected a value for $name.");
            }
        } else {
            throw new InvalidArgumentException("Unknown option: $name. Use --help to see the benchmark options.");
        }

        $key = substr($name, 2);
        if (isset($options[$key])) {
            throw new InvalidArgumentException("Option given twice: $name.");
        }
        $options[$key] = $value;
    }

    return $options;
}

function checkBenchmarkInterruption(): void
{
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
}

/** @return array<string, array{countries: array<string, int>, meters: int, grids: int, mixed: bool}> */
function benchmarkScenarios(): array
{
    $reference = ['countries' => ['BE' => 10, 'FR' => 10], 'meters' => 1, 'grids' => 1, 'mixed' => false];

    return [
        'reference' => $reference,
        'foyers-10' => ['countries' => ['BE' => 5, 'FR' => 5]] + $reference,
        'foyers-80' => ['countries' => ['BE' => 40, 'FR' => 40]] + $reference,
        'compteurs-2' => ['meters' => 2] + $reference,
        'compteurs-4' => ['meters' => 4] + $reference,
        'grilles-2' => ['grids' => 2] + $reference,
        'grilles-4' => ['grids' => 4] + $reference,
        'mixte-40' => ['countries' => ['BE' => 24, 'FR' => 12, 'NL' => 4], 'mixed' => true] + $reference,
    ];
}

function benchmarkConnection(string $socket, string $user, string $database = ''): PDO
{
    return new PDO("mysql:unix_socket=$socket;dbname=$database;charset=utf8mb4", $user, '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => true,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ]);
}

/**
 * @param array<string, int> $countries
 * @return array<string, int>
 */
function seedSqlBenchmark(PDO $pdo, array $countries, int $meters, int $grids, bool $mixed): array
{
    $user = $pdo->prepare("INSERT INTO users (oidc_iss, oidc_sub) VALUES ('sql-benchmark', ?)");
    $profile = $pdo->prepare('INSERT INTO user_profiles (user_id, country) VALUES (?, ?)');
    $meter = $pdo->prepare('INSERT INTO meters (user_id, country, energy_type) VALUES (?, ?, ?)');
    $register = $pdo->prepare('INSERT INTO meter_registers (meter_id, register_key) VALUES (?, ?)');
    // Les séquences virtuelles MariaDB génèrent les séries sans transférer les relevés depuis PHP.
    $reading = $pdo->prepare('INSERT INTO meter_readings (register_id, reading_at, index_value)
        SELECT ?, DATE_ADD(?, INTERVAL seq HOUR), 1000 + seq * ?
        FROM seq_0_to_8760');
    $utility = $pdo->prepare('INSERT INTO utility_readings (user_id, meter_id, energy_type, reading_at, counter_m3)
        SELECT ?, ?, ?, DATE_ADD(?, INTERVAL seq DAY), 100 + seq * ?
        FROM seq_0_to_365');
    $grid = $pdo->prepare("INSERT INTO tariff_grids (user_id, country, energy_type, name, valid_from, valid_to)
        VALUES (?, ?, 'electricity', 'Benchmark', ?, ?)");
    $line = $pdo->prepare("INSERT INTO tariff_grid_lines (tariff_grid_id, line_key, component_kind, amount_per_kwh)
        VALUES (?, 'energy', 'energy_flat', ?)");

    $households = 0;
    $registers = 0;
    $electricMeters = 0;
    $utilityMeters = 0;
    $tariffs = 0;
    $pdo->beginTransaction();
    foreach ($countries as $country => $count) {
        for ($household = 0; $household < $count; $household++) {
            checkBenchmarkInterruption();
            $user->execute([++$households]);
            $userId = (int) $pdo->lastInsertId();
            $profile->execute([$userId, $country]);
            $hasUtilities = $mixed && $country !== 'NL' && $household < intdiv($count, 2);
            $meterCount = $hasUtilities ? 2 : $meters;
            $increment = (25 + $household % 7) / 100;
            for ($number = 1; $number <= $meterCount; $number++) {
                $meter->execute([$userId, $country, 'electricity']);
                $meterId = (int) $pdo->lastInsertId();
                $electricMeters++;
                $keys = $hasUtilities && $number === 2 ? ['import_t1', 'import_t2'] : ['import_t1'];
                foreach ($keys as $key) {
                    $register->execute([$meterId, $key]);
                    $reading->execute([(int) $pdo->lastInsertId(), BENCHMARK_FROM, $increment]);
                    $registers++;
                }
            }

            $boundaries = match ($hasUtilities ? 4 : $grids) {
                4 => [BENCHMARK_FROM, '2026-11-08', '2026-11-15', '2026-11-22', null],
                2 => [BENCHMARK_FROM, '2026-11-15', null],
                default => [BENCHMARK_FROM, null],
            };
            for ($segment = 0; $segment < count($boundaries) - 1; $segment++) {
                $grid->execute([$userId, $country, $boundaries[$segment], $boundaries[$segment + 1]]);
                $line->execute([(int) $pdo->lastInsertId(), 0.30 + $segment / 100]);
                $tariffs++;
            }

            if ($hasUtilities) {
                foreach (['gas' => 3.2, 'water' => 0.35] as $energy => $volume) {
                    $meter->execute([$userId, $country, $energy]);
                    $utility->execute([$userId, (int) $pdo->lastInsertId(), $energy, BENCHMARK_FROM, $volume]);
                    $utilityMeters++;
                }
            }
        }
    }
    $pdo->commit();

    $expected = [
        'users' => $households,
        'user_profiles' => $households,
        'meters' => $electricMeters + $utilityMeters,
        'meter_registers' => $registers,
        'meter_readings' => $registers * 8761,
        'utility_readings' => $utilityMeters * 366,
        'tariff_grids' => $tariffs,
        'tariff_grid_lines' => $tariffs,
    ];
    foreach ($expected as $table => $rows) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== $rows) {
            throw new RuntimeException("Unexpected row count in $table, expected $rows.");
        }
    }

    $tables = implode(', ', [...array_keys($expected), 'dynamic_prices']);
    foreach ($pdo->query("ANALYZE TABLE $tables")->fetchAll() as $row) {
        if ($row['Msg_type'] === 'error') {
            throw new RuntimeException((string) $row['Msg_text']);
        }
    }

    return $expected;
}

/**
 * @param Closure(): array<string, mixed> $run
 * @return array{result: array<string, mixed>, queries: int, milliseconds: list<float>, median_ms: float, min_ms: float, max_ms: float, plans: list<array{sql: string, explain: list<array<string, mixed>>}>}
 */
function measureSqlBenchmark(PDO $admin, PDO $pdo, Closure $run): array
{
    $thread = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $previousOutput = (string) $admin->query('SELECT @@GLOBAL.log_output')->fetchColumn();
    $traceStart = (string) $admin->query('SELECT CURRENT_TIMESTAMP(6)')->fetchColumn();
    $admin->exec("SET GLOBAL log_output = 'TABLE'");
    try {
        $admin->exec('SET GLOBAL general_log = ON');
        $result = $run();
    } finally {
        $admin->exec('SET GLOBAL general_log = OFF');
        $admin->exec('SET GLOBAL log_output = ' . $admin->quote($previousOutput));
    }

    checkBenchmarkInterruption();
    $statements = $admin->prepare("SELECT argument FROM mysql.general_log
        WHERE thread_id = ? AND event_time >= ? AND command_type = 'Query' ORDER BY event_time");
    $statements->execute([$thread, $traceStart]);
    $plans = [];
    foreach ($statements->fetchAll(PDO::FETCH_COLUMN) as $sql) {
        if (preg_match('/^\s*(SELECT|WITH)\b/i', (string) $sql) !== 1) {
            throw new RuntimeException('An audited path executed a statement outside SELECT or WITH.');
        }
        $plans[] = ['sql' => (string) $sql, 'explain' => $pdo->query("EXPLAIN $sql")->fetchAll()];
    }
    if ($plans === []) {
        throw new RuntimeException('MariaDB general log returned no statements for the audited connection.');
    }

    $milliseconds = [];
    for ($pass = 0; $pass < BENCHMARK_REPETITIONS; $pass++) {
        checkBenchmarkInterruption();
        $start = hrtime(true);
        $replay = $run();
        $milliseconds[] = round((hrtime(true) - $start) / 1e6, 3);
        if ($replay !== $result) {
            throw new RuntimeException('The measured path returned different results across passes.');
        }
    }
    $sorted = $milliseconds;
    sort($sorted);
    return [
        'result' => $result,
        'queries' => count($plans),
        'milliseconds' => $milliseconds,
        'median_ms' => $sorted[intdiv(BENCHMARK_REPETITIONS, 2)],
        'min_ms' => min($milliseconds),
        'max_ms' => max($milliseconds),
        'plans' => $plans,
    ];
}

/**
 * @param array{countries: array<string, int>, meters: int, grids: int, mixed: bool} $scenario
 * @return array<string, mixed>
 */
function runSqlBenchmark(PDO $admin, string $socket, string $user, string $schema, array $scenario): array
{
    $database = 'energy_benchmark_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE $database CHARACTER SET utf8mb4");
    try {
        $pdo = benchmarkConnection($socket, $user, $database);
        $timezone = new DateTimeZone('UTC');
        // Le schéma initialise le premier mois publiable à partir de la date d'installation.
        $installation = new DateTimeImmutable(BENCHMARK_INSTALLATION, $timezone);
        $pdo->exec('SET timestamp = ' . $installation->getTimestamp());
        $ddl = $pdo->query($schema);
        while ($ddl->nextRowset()) {
            // Consomme les réponses de l'import avant de réutiliser la connexion.
        }
        $ddl->closeCursor();
        $counts = seedSqlBenchmark($pdo, ...$scenario);

        $from = new DateTimeImmutable(BENCHMARK_FROM, $timezone);
        $to = new DateTimeImmutable(BENCHMARK_TO, $timezone);
        $publication = new DateTimeImmutable(BENCHMARK_PUBLICATION, $timezone);
        $paths = [
            'history' => static fn (PDO $db): array => (new ElectricityReadingRepository($db, 1))->getHistoryPage(25, 0),
            'monthly_cost' => static fn (PDO $db): array => (new CostCalculationService(
                new ElectricityReadingRepository($db, 1),
                new TariffRepository($db, 1),
                new UtilityReadingRepository($db, 1, 'gas'),
                new TariffCalculatorService(),
            ))->estimateMonthElectricity(2026, 11),
            'annual_overview' => static fn (PDO $db): array => (new StatisticsService(new StatisticsRepository($db)))
                ->publicOverview($from, $to),
        ];
        if (class_exists(StatisticsPublisher::class)) {
            $publisher = new StatisticsPublisher(new StatisticsRepository($pdo), new StatisticsPublicationRepository($pdo));
            if (!$publisher->publish($publication)) {
                throw new RuntimeException('Could not generate the synthetic November publication.');
            }
            $paths['published_overview'] = static fn (PDO $db): array => StatisticsService::published($db, $publication)
                ->publicOverview($from, $to);
        }

        $measurements = [];
        foreach ($paths as $name => $path) {
            // Une connexion par parcours pour que la capture exclue le seed, les EXPLAIN et les autres parcours.
            $connection = benchmarkConnection($socket, $user, $database);
            $connection->exec('SET timestamp = ' . $publication->getTimestamp());
            $measurement = measureSqlBenchmark($admin, $connection, static fn (): array => $path($connection));
            $result = $measurement['result'];
            $valid = match ($name) {
                'history' => is_array($result['items']) && count($result['items']) === 25 && $result['previous'] !== null,
                'monthly_cost' => $result['available'] === true
                    && is_array($result['tariff_segments'])
                    && count($result['tariff_segments']) === ($scenario['mixed'] ? 4 : $scenario['grids']),
                default => benchmarkValidOverview($result, $scenario['mixed']),
            };
            if (!$valid) {
                throw new RuntimeException("Unexpected application result for $name.");
            }
            unset($measurement['result']);
            $measurements[$name] = $measurement;
        }

        return ['configuration' => $scenario, 'rows' => $counts, 'paths' => $measurements];
    } finally {
        // Une connexion qui a échoué pendant le seed peut conserver les verrous de métadonnées.
        // Le DROP exécuté par la connexion d'administration attendrait alors sa propre transaction.
        try {
            foreach ([$connection ?? null, $pdo ?? null] as $session) {
                if ($session !== null && $session->inTransaction()) {
                    $session->rollBack();
                }
            }
        } finally {
            $admin->exec("DROP DATABASE $database");
        }
    }
}

/** @param array<string, mixed> $overview */
function benchmarkValidOverview(array $overview, bool $mixed): bool
{
    foreach (['electricity', 'gas', 'water'] as $energy) {
        if (!is_array($overview[$energy])) {
            return false;
        }
        $expected = $energy === 'electricity' || $mixed ? ['BE', 'FR'] : [];
        if (array_column($overview[$energy], 'country') !== $expected) {
            return false;
        }
    }
    return true;
}

try {
    $options = benchmarkOptions($argv);
    $scenarios = benchmarkScenarios();
    if (isset($options['help'])) {
        fwrite(STDOUT, "Usage: php app/tools/benchmark_sql.php --socket=PATH --user=USER [--scenario=NAME] [--checkout=DIR]\n");
        fwrite(STDOUT, 'Scenarios (default: all): ' . implode(', ', array_keys($scenarios)) . PHP_EOL);
        exit(0);
    }
    $name = $options['scenario'] ?? 'all';
    if ($name !== 'all') {
        $scenarios = [$name => $scenarios[$name] ?? throw new InvalidArgumentException("Unknown scenario: $name.")];
    }
    $socket = realpath($options['socket'] ?? '');
    $user = $options['user'] ?? throw new InvalidArgumentException('Provide --user for Unix socket authentication.');
    if ($socket === false || str_contains($socket, ';') || filetype($socket) !== 'socket'
        || (fileperms(dirname($socket)) & 0077) !== 0) {
        throw new InvalidArgumentException('Provide a MariaDB socket in a private directory (mode 0700).');
    }

    $checkout = realpath($options['checkout'] ?? dirname(__DIR__, 2));
    if ($checkout === false || !is_readable($checkout . '/vendor/autoload.php')) {
        throw new InvalidArgumentException('The benchmark checkout must have its Composer dependencies installed.');
    }
    require $checkout . '/vendor/autoload.php';
    $schema = file_get_contents($checkout . '/app/sql/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Could not read the benchmark checkout schema.');
    }

    $admin = benchmarkConnection($socket, $user);
    $server = $admin->query('SELECT VERSION() AS version, @@GLOBAL.skip_networking AS socket_only,
        @@GLOBAL.innodb_buffer_pool_size AS buffer_pool_bytes')->fetch();
    if ($server === false || (int) $server['socket_only'] !== 1
        || !str_contains((string) $server['version'], 'MariaDB')) {
        throw new RuntimeException('Use a dedicated MariaDB server started with --skip-networking.');
    }
    if ((int) $admin->query("SELECT GET_LOCK('energy_cost_sql_benchmark', 0)")->fetchColumn() !== 1
        || (int) $admin->query('SELECT @@GLOBAL.general_log')->fetchColumn() !== 0) {
        throw new RuntimeException('The benchmark needs an idle MariaDB instance with its general log off.');
    }

    $git = 'git -C ' . escapeshellarg($checkout);
    $revision = exec($git . ' rev-parse --verify HEAD', result_code: $gitStatus);
    if ($gitStatus !== 0) {
        throw new RuntimeException('The benchmark checkout must have an identifiable Git revision.');
    }
    $sourceStatus = exec(
        $git . ' status --porcelain --untracked-files=all -- app/src app/sql/schema.sql composer.json composer.lock',
        result_code: $gitStatus,
    );
    if ($gitStatus !== 0) {
        throw new RuntimeException('Could not inspect local changes in the benchmark checkout.');
    }

    if (function_exists('pcntl_signal')) {
        // Les signaux sont traités aux points de contrôle, où les blocs finally sont déjà actifs.
        pcntl_async_signals(false);
        $interrupt = static function (int $signal): never {
            throw new RuntimeException("Benchmark interrupted by signal $signal.");
        };
        pcntl_signal(SIGINT, $interrupt);
        pcntl_signal(SIGTERM, $interrupt);
    }

    $report = [
        'revision' => $revision,
        'source_dirty' => $sourceStatus !== '',
        'php' => PHP_VERSION,
        'mariadb' => $server['version'],
        'buffer_pool_bytes' => (int) $server['buffer_pool_bytes'],
        'scenarios' => [],
    ];
    foreach ($scenarios as $name => $scenario) {
        checkBenchmarkInterruption();
        fwrite(STDERR, "Measuring $name..." . PHP_EOL);
        $report['scenarios'][$name] = runSqlBenchmark($admin, $socket, $user, $schema, $scenario);
    }
    checkBenchmarkInterruption();
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
