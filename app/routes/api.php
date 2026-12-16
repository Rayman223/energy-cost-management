<?php

declare(strict_types=1);

use App\Http\Controller\BatteryReadingController;
use App\Http\Controller\CostController;
use App\Http\Controller\IngestController;
use App\Http\Controller\MeterEntryController;
use App\Http\Controller\ReadingDeletionController;
use App\Http\Controller\ReadingsController;
use App\Http\Controller\TariffController;
use App\Http\JsonResponse;
use App\Http\MeterResolver;
use App\Http\Request;
use App\Http\Router;
use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\Infrastructure\Database;
use App\Repository\ApiTokenRepository;
use App\Repository\BatteryReadingRepository;
use App\Repository\BatteryRepository;
use App\Repository\DynamicPriceRepository;
use App\Repository\ElectricityReadingRepository;
use App\Repository\MeterRepository;
use App\Repository\LoadProfileRepository;
use App\Repository\TariffRepository;
use App\Repository\UserRepository;
use App\Repository\UtilityReadingRepository;
use App\Security\ApiToken;
use App\Security\AuthGuard;
use App\Security\UserContext;
use App\Security\WebAccessGuard;
use App\Service\AnnualConsumptionService;
use App\Service\CostCalculationService;
use App\Service\ReadingGranularityPolicy;
use App\Service\TariffCalculatorService;
use App\Service\UtilityConsumptionSeriesService;
use App\Support\DynamicPricing;
use App\Support\Limits;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$stage = 'api/bootstrap';
try {
    $config = require __DIR__ . '/../bootstrap.php';
    SecurityHeaders::send();

    // Les jetons Bearer sont vérifiés en base avant le dispatch.
    $stage = 'api/database';
    $pdo = (new Database($config['database']))->pdo();

    // ── Authentification : jeton Bearer (machines) OU session/Basic (navigateur) ─
    $stage = 'api/authentication';
    $security = $config['web_security'] ?? [];
    $security = is_array($security) ? $security : [];

    $bearer   = ApiToken::fromAuthorizationHeader(
        isset($_SERVER['HTTP_AUTHORIZATION']) ? (string) $_SERVER['HTTP_AUTHORIZATION']
            : (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : null)
    );
    $viaToken = false;

    if ($bearer !== null && str_starts_with($bearer, ApiToken::TOKEN_PREFIX)) {
        // L'allowlist IP (si configurée) s'applique aussi aux agents.
        WebAccessGuard::enforceIp($security, true);

        $tokenRepo = new ApiTokenRepository($pdo);
        $auth = $tokenRepo->authenticate($bearer);
        if ($auth === null) {
            JsonResponse::error('Invalid or revoked token', 401)->send();
            exit;
        }

        $rateLimit = (int) ($config['api']['rate_limit_per_hour'] ?? 600);
        if ($tokenRepo->consumeRateLimit($auth['token_id'], $rateLimit) === false) {
            JsonResponse::error('Rate limit exceeded', 429)->send();
            exit;
        }

        $userId   = $auth['user_id'];
        $viaToken = true;
    } else {
        AuthGuard::protect($config, true);
        $userId = UserContext::currentWebUserId($pdo, $config);
    }

    $request = Request::fromGlobals($viaToken);
    if (!$viaToken
        && $request->method() === 'POST'
        && !Request::isJsonContentType((string) ($_SERVER['CONTENT_TYPE'] ?? ''))
    ) {
        JsonResponse::error('Content-Type must be application/json', 415)->send();
        return;
    }

    // ── Wiring des repositories scopés ──────────────────────────────────────────
    $stage = 'api/setup';
    $users      = new UserRepository($pdo);
    $isAdmin    = ($users->findById($userId)?->isAdmin()) ?? false;
    $profile    = $users->getProfile($userId);

    // Zone de marché ENTSO-E de l'utilisateur (profil), sinon celle de la config.
    $zone = $profile?->biddingZone;
    $zone = ($zone !== null && $zone !== '')
        ? $zone
        : (string) ($config['dynamic_prices']['bidding_zone'] ?? DynamicPriceRepository::DEFAULT_ZONE);

    $elecRepo   = new ElectricityReadingRepository($pdo, $userId, $profile->timezone ?? 'UTC');
    // Fuseau passé au repository : il y lit la date de FERMETURE d'un compteur
    // (#55), qui est une date et non un instant. Sans lui, un foyer à l'ouest de
    // Greenwich se verrait refuser un relevé encore daté de la veille chez lui.
    $gasRepo    = new UtilityReadingRepository($pdo, $userId, 'gas', null, $profile->timezone ?? 'UTC');
    $waterRepo  = new UtilityReadingRepository($pdo, $userId, 'water', null, $profile->timezone ?? 'UTC');
    $tariffRepo = new TariffRepository($pdo, $userId, $isAdmin);
    $dynPriceRepo = new DynamicPriceRepository($pdo, $zone);
    $costSvc    = new CostCalculationService(
        legacyRepo: $elecRepo,
        tariffRepo: $tariffRepo,
        gasRepo: $gasRepo,
        calculator: new TariffCalculatorService(),
        dynamicPriceRepo: $dynPriceRepo,
        dynamicEnabled: DynamicPricing::isEnabled($config),
        waterRepo: $waterRepo,
        supplierMarkupPerKwh: $profile->supplierMarkupPerKwh ?? 0.0,
        tariffTimezone: $profile->timezone ?? 'UTC',
        loadProfileRepo: new LoadProfileRepository($pdo),
    );

    // Plafonnement des index élec par registre et par créneau aligné (issue #165) :
    // un index par MTU de 15 min, QUEL QUE SOIT le mode de tarification (#93). Le pas
    // de relevé appartient au compteur, pas au contrat : le faire suivre la résolution
    // de facturation (issue #10) privait de courbe de charge tout utilisateur en tarif
    // fixe ou indexé au mois. Le kill-switch `dynamic_prices.enabled` ne joue donc plus
    // ici — la saisie d'index ne dépend pas de l'import de prix de marché — mais garde
    // tous ses autres effets (calcul dynamique, /reconciliation, choix du mode).
    // Fuseau de l'utilisateur pour délimiter le créneau (repli UTC neutre si pas de
    // profil). Construit DANS le bootstrap gardé : la politique valide le DateTimeZone
    // du profil, et un identifiant devenu illisible doit dégrader en 503 JSON, pas en
    // fatal nu.
    $userTimezone = $profile->timezone ?? 'UTC';
    $elecThrottle = ReadingGranularityPolicy::electricityDefault($userTimezone);

    // Compteur visé par les écritures et les historiques (#55). Les rapports, eux,
    // somment tout le parc et n'acceptent pas de `meter_id` : ce résolveur ne sert
    // qu'aux chemins qui désignent UN compteur.
    $meterResolver = new MeterResolver(new MeterRepository($pdo, $userId, Limits::metersPerEnergy($config)));

    $readings = new ReadingsController($elecRepo, $gasRepo, $waterRepo, new UtilityConsumptionSeriesService(), $meterResolver);
    $cost     = new CostController($costSvc, new AnnualConsumptionService($costSvc), DynamicPricing::isEnabled($config));
    $tariffs  = new TariffController($tariffRepo);
    $entries  = new MeterEntryController($gasRepo, $waterRepo, $elecRepo, $elecThrottle, $meterResolver);
    $deletion = new ReadingDeletionController($gasRepo, $waterRepo, $elecRepo, $meterResolver);
    $ingest   = new IngestController($elecRepo, $gasRepo, $waterRepo, $elecThrottle, $meterResolver);
    // Batteries (#26) : le repository d'index est scopé sur UNE batterie, connue
    // seulement à la lecture de la requête — d'où une fabrique plutôt qu'une instance.
    // Le plafond est d'un relevé par jour civil de l'utilisateur, sans lien avec la
    // grille tarifaire : la valorisation est mensuelle.
    $batteries = new BatteryReadingController(
        new BatteryRepository($pdo, $userId, Limits::metersPerEnergy($config)),
        static fn (int $batteryId): BatteryReadingRepository => new BatteryReadingRepository($pdo, $userId, $batteryId, $userTimezone),
        $userTimezone,
    );

    $router = new Router();

    // ── Ingestion (agents) : unitaire + batch, idempotente. ───────────────────────
    // SEULES routes autorisées à un jeton Bearer (scope « ingest ») : un jeton
    // d'agent compromis ne peut donc que pousser des index, pas lire les données ni
    // écrire des tarifs. L'affinage multi-scopes viendra en P7.
    $router->add('POST', 'ingest_electricity', $ingest->electricity(...));
    $router->add('POST', 'ingest_gas',         $ingest->gas(...));
    $router->add('POST', 'ingest_water',       $ingest->water(...));
    $router->add('POST', 'ingest_battery',     $batteries->ingest(...));

    // ── Routes de session (navigateur) : refusées aux requêtes par jeton ──────────
    if ($viaToken === false) {
        // GET (la route « live » a été retirée en P4 : plus de polling des compteurs LAN)
        $router->add('GET', 'today',          $readings->today(...));
        $router->add('GET', 'monthly_delta',  $readings->monthlyDelta(...));
        $router->add('GET', 'chart_data',     $readings->chartData(...));
        $router->add('GET', 'gas_history',    $readings->gasHistory(...));
        $router->add('GET', 'water_history',  $readings->waterHistory(...));
        $router->add('GET', 'electricity_history', $readings->electricityHistory(...));
        $router->add('GET', 'gas_monthly_series',   $readings->gasMonthlySeries(...));
        $router->add('GET', 'water_monthly_series', $readings->waterMonthlySeries(...));
        $router->add('GET', 'electricity_monthly_series', $readings->electricityMonthlySeries(...));
        $router->add('GET', 'battery_history', $batteries->history(...));
        $router->add('GET', 'month_cost',     $cost->monthCost(...));
        $router->add('GET', 'cost_estimate',  $cost->costEstimate(...));
        $router->add('GET', 'gas_cost',       $cost->gasCost(...));
        $router->add('GET', 'gas_month_cost', $cost->gasMonthCost(...));
        $router->add('GET', 'water_month_cost', $cost->waterMonthCost(...));
        $router->add('GET', 'annual_consumption', $cost->annualConsumption(...));
        $router->add('GET', 'tariffs',        $tariffs->index(...));

        // POST (saisie manuelle + tarifs)
        $router->add('POST', 'electricity_entry', $entries->electricity(...));
        $router->add('POST', 'gas_entry',         $entries->gas(...));
        $router->add('POST', 'water_entry',       $entries->water(...));
        $router->add('POST', 'battery_entry',     $batteries->entry(...));
        $router->add('POST', 'save_tariff', $tariffs->save(...));

        // POST (suppression de relevés) : par ligne (gaz/eau par id, élec par
        // horodatage) ou tous les relevés du compteur visé (« Tout supprimer »).
        $router->add('POST', 'delete_gas_reading',         $deletion->gasReading(...));
        $router->add('POST', 'delete_water_reading',       $deletion->waterReading(...));
        $router->add('POST', 'delete_electricity_reading', $deletion->electricityReading(...));
        $router->add('POST', 'delete_gas_all',             $deletion->gasAll(...));
        $router->add('POST', 'delete_water_all',           $deletion->waterAll(...));
        $router->add('POST', 'delete_electricity_all',     $deletion->electricityAll(...));
        $router->add('POST', 'delete_electricity_meter',   $deletion->electricityMeter(...));
        $router->add('POST', 'delete_battery_reading',      $batteries->deleteReading(...));
        $router->add('POST', 'delete_battery_readings_all', $batteries->deleteAll(...));

        // La gestion des jetons API se fait sur la page « Mon compte » (account.php).
    }
} catch (\Throwable $e) {
    // Le bootstrap peut échouer avant que Composer soit disponible.
    require_once __DIR__ . '/../src/Http/JsonResponse.php';
    if ($stage === 'api/bootstrap' && class_exists(SecurityHeaders::class)) {
        SecurityHeaders::send();
    }
    ServerError::json($e, $stage, 503)->send();

    return;
}

$router->dispatch($request)->send();
