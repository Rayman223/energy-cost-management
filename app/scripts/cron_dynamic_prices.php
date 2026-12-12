<?php

declare(strict_types=1);

use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Repository\DynamicPriceRepository;
use App\Service\DynamicPriceBackfill;
use App\Service\EntsoePriceClient;
use App\Service\EntsoePriceParser;
use App\Service\ScheduledTaskRunner;

/**
 * Récupère les prix day-ahead du marché spot (ENTSO-E) et les stocke en base,
 * pour TOUTES les zones de marché utilisées : celles des profils utilisateurs
 * (user_profiles.bidding_zone) + la zone par défaut de la config.
 *
 * À planifier après la publication day-ahead (~13h CET), avec une passe de
 * rattrapage si la publication est en retard — l'upsert étant idempotent :
 *   30 13,18 * * *  php /var/www/energy-cost-management/app/scripts/cron_dynamic_prices.php
 *
 * Sur Unraid, passer par app/scripts/cron_dynamic_prices_unraid.sh.
 * Pour un rattrapage : --from=AAAA-MM-JJ --to=AAAA-MM-JJ --zone=EIC (bornes UTC).
 * Guide complet : app/docs/entsoe-dynamic-prices.md
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$arguments = array_slice($argv, 1);
try {
    $backfill = $arguments === [] ? null : DynamicPriceBackfill::fromArguments($arguments);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}

$config = require __DIR__ . '/../bootstrap.php';

/** @var array<string,mixed> $dynCfg */
$dynCfg = $config['dynamic_prices'] ?? [];

if (($dynCfg['enabled'] ?? false) !== true) {
    if ($backfill !== null) {
        fwrite(STDERR, "[ERROR] Rattrapage indisponible : tarif dynamique désactivé.\n");
        exit(1);
    }
    echo "[SKIP] Tarif dynamique désactivé (dynamic_prices.enabled = false).\n";
    exit(0);
}

$provider = $dynCfg['provider'] ?? 'entsoe';
if ($provider !== 'entsoe') {
    echo '[ERROR] Provider non supporté: ' . (string) $provider . "\n";
    exit(1);
}

$token = (string) ($dynCfg['security_token'] ?? '');
if ($token === '' || $token === 'change_me') {
    echo "[ERROR] Token ENTSO-E manquant (dynamic_prices.security_token).\n";
    exit(1);
}

$runner = new ScheduledTaskRunner(dirname(__DIR__, 2));
$exitIfPaused = static function () use ($runner): void {
    if ($runner->isPaused()) {
        echo "[SKIP] Import des prix interrompu avant la prochaine requête ENTSO-E (tâches suspendues).\n";
        exit(ScheduledTaskRunner::EXIT_SKIPPED);
    }
};
$exitIfPaused();

$database = new Database($config['database']);
$pdo      = $database->pdo();

// Zones à couvrir : zone de config + zones distinctes des profils utilisateurs.
$zones = [(string) ($dynCfg['bidding_zone'] ?? DynamicPriceRepository::DEFAULT_ZONE)];
$stmt  = $pdo->query(
    "SELECT DISTINCT bidding_zone FROM user_profiles WHERE bidding_zone IS NOT NULL AND bidding_zone <> ''"
);
if ($stmt !== false) {
    foreach ($stmt->fetchAll() as $row) {
        $zones[] = (string) $row['bidding_zone'];
    }
}
$zones = array_values(array_unique($zones));
if ($backfill !== null) {
    if (!in_array($backfill->zone, $zones, true)) {
        fwrite(STDERR, "[ERROR] La zone de rattrapage n’est pas configurée.\n");
        exit(1);
    }
    $zones = [$backfill->zone];
}

// Fenêtre : aujourd'hui 00:00 → après-demain 00:00 (locale) afin de couvrir
// le jour courant et le jour J+1 publié en day-ahead.
$from = $backfill->from ?? new DateTimeImmutable('today 00:00');
$to   = $backfill->to ?? $from->modify('+2 days');

$http = new HttpClient();
$parser = new EntsoePriceParser();
$hadError = false;
foreach ($zones as $zone) {
    $exitIfPaused();
    $client = new EntsoePriceClient(
        get:           $http->get(...),
        parser:        $parser,
        apiUrl:        (string) ($dynCfg['api_url'] ?? 'https://web-api.tp.entsoe.eu/api'),
        securityToken: $token,
        biddingZone:   $zone,
        waitBeforeRetry: static function (int $attempt, int $delay, int $status, int $errno) use ($zone, $exitIfPaused): void {
            $exitIfPaused();
            echo sprintf(
                "[RETRY] %s : ENTSO-E HTTP %d, cURL %d. Tentative %d dans %d s.\n",
                $zone,
                $status,
                $errno,
                $attempt,
                $delay,
            );
            sleep($delay);
            $exitIfPaused();
        },
        timeout:       (int) ($dynCfg['timeout'] ?? 30),
    );

    try {
        $prices = $client->fetchDayAheadPrices($from, $to);
        if ($backfill !== null) {
            $prices = $backfill->filterPrices($prices);
        }
    } catch (\Throwable $e) {
        echo "[ERROR] {$zone} : " . $e->getMessage() . "\n";
        $hadError = true;
        continue;
    }

    if ($prices === []) {
        $level = $backfill !== null ? 'ERROR' : 'WARN';
        echo "[{$level}] {$zone} : aucun prix retourné pour la fenêtre demandée.\n";
        $hadError = $hadError || $backfill !== null;
        continue;
    }

    $repo  = new DynamicPriceRepository($pdo, $zone);
    $count = $repo->upsertPrices($prices, $provider);

    echo sprintf("[OK] %s : %d prix enregistrés (%s → %s).\n", $zone, $count, $from->format('Y-m-d'), $to->format('Y-m-d'));
}

exit($hadError ? 1 : 0);
