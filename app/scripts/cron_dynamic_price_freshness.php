<?php

declare(strict_types=1);

use App\Infrastructure\Database;
use App\Repository\DynamicPriceRepository;
use App\Service\DynamicPriceFreshness;
use App\Support\DynamicPricing;

try {
    $config = require __DIR__ . '/../bootstrap.php';
    if (!DynamicPricing::isEnabled($config)) {
        echo "[SKIP] Tarif dynamique désactivé.\n";
        exit(0);
    }

    $timezone = getenv('EC_SCHEDULER_TZ');
    if ($timezone === false || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
        fwrite(STDERR, "[ERROR] EC_SCHEDULER_TZ doit contenir le fuseau IANA du scheduler.\n");
        exit(1);
    }
    $zoneClock = new DateTimeZone($timezone);
    [$from, $to] = DynamicPriceFreshness::dueWindow(new DateTimeImmutable('now', $zoneClock));
    $day = $from->setTimezone(new DateTimeZone(DynamicPriceFreshness::DELIVERY_TIMEZONE))->format('Y-m-d');
    $expectedSeconds = $to->getTimestamp() - $from->getTimestamp();
    $pdo = (new Database($config['database']))->pdo();
    $defaultZone = (string) ($config['dynamic_prices']['bidding_zone'] ?? DynamicPriceRepository::DEFAULT_ZONE);
    $zones = (new DynamicPriceRepository($pdo, $defaultZone))->monitoredZones();

    $incomplete = false;
    foreach ($zones as $zone) {
        $prices = new DynamicPriceRepository($pdo, $zone);
        $missing = DynamicPriceFreshness::missingSeconds($from, $to, $prices->coveredPeriods($from, $to));
        $incomplete = $incomplete || $missing > 0;
        printf(
            "[%s] zone=%s date=%s fuseau_marche=%s secondes_manquantes=%d secondes_attendues=%d\n",
            $missing === 0 ? 'OK' : 'MISSING',
            json_encode($zone, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            $day,
            DynamicPriceFreshness::DELIVERY_TIMEZONE,
            $missing,
            $expectedSeconds,
        );
    }
    exit($incomplete ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "[ERROR] Contrôle de fraîcheur indisponible. Vérifier la configuration et la connexion SQL.\n");
    exit(1);
}
