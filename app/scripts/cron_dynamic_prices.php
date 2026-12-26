<?php

declare(strict_types=1);

use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Repository\DynamicPriceRepository;
use App\Service\DynamicPriceBackfill;
use App\Service\DynamicPriceFreshness;
use App\Service\EntsoePriceClient;
use App\Service\EntsoePriceParser;
use App\Service\EntsoeTemporaryFailure;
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

$defaultZone = (string) ($dynCfg['bidding_zone'] ?? DynamicPriceRepository::DEFAULT_ZONE);
$zones = (new DynamicPriceRepository($pdo, $defaultZone))->monitoredZones();
if ($backfill !== null) {
    if (!in_array($backfill->zone, $zones, true)) {
        fwrite(STDERR, "[ERROR] La zone de rattrapage n’est pas configurée.\n");
        exit(1);
    }
    $zones = [$backfill->zone];
}

// Utiliser les mêmes journées de livraison que le contrôle de fraîcheur.
$from = $backfill->from ?? new DateTimeImmutable('today', new DateTimeZone(DynamicPriceFreshness::DELIVERY_TIMEZONE));
$to   = $backfill->to ?? $from->modify('+2 days');

$http = new HttpClient();
$parser = new EntsoePriceParser();
$hadError = false;
$usedStoredPrices = false;
foreach ($zones as $zone) {
    $exitIfPaused();
    $repo = new DynamicPriceRepository($pdo, $zone);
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
        $message = $e->getMessage();
        if ($backfill === null && $e instanceof EntsoeTemporaryFailure) {
            try {
                if (DynamicPriceFreshness::missingSeconds($from, $to, $repo->coveredPeriods($from, $to)) === 0) {
                    echo "[WARN] {$zone} : {$message} ; la fenêtre est déjà intégralement couverte en base.\n";
                    $usedStoredPrices = true;
                    continue;
                }
            } catch (PDOException $coverageError) {
                $message .= " ; vérification de la couverture en base impossible ({$coverageError->getCode()}).";
            }
        }
        echo "[ERROR] {$zone} : {$message}\n";
        $hadError = true;
        continue;
    }

    if ($prices === []) {
        $level = $backfill !== null ? 'ERROR' : 'WARN';
        echo "[{$level}] {$zone} : aucun prix retourné pour la fenêtre demandée.\n";
        $hadError = $hadError || $backfill !== null;
        continue;
    }

    $count = $repo->upsertPrices($prices, $provider);

    echo sprintf("[OK] %s : %d prix enregistrés (%s → %s).\n", $zone, $count, $from->format('Y-m-d'), $to->format('Y-m-d'));
}

if ($hadError) {
    exit(1);
}
// Keep pending alerts until an actual refresh has succeeded.
exit($usedStoredPrices ? ScheduledTaskRunner::EXIT_SKIPPED : 0);
