<?php

declare(strict_types=1);

use App\Domain\Battery;
use App\Domain\Meter;
use App\Infrastructure\Database;
use App\Repository\ApiTokenRepository;
use App\Repository\BatteryRepository;
use App\Repository\MeterRepository;
use App\Repository\TariffRepository;
use App\Repository\UserRepository;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = require __DIR__ . '/../../app/bootstrap.php';
$db = $config['database'];
$issuer = $config['oidc']['providers']['recipe']['issuer'] ?? null;
if (($db['host'] ?? null) !== '127.0.0.1' || !str_ends_with($db['name'], '_http_test')
    || !is_string($issuer) || parse_url($issuer, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Use a disposable local *_http_test database and the local recipe issuer.');
}

$pdo = (new Database($db))->pdo();
if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
    throw new RuntimeException('The HTTP fixture requires an empty database.');
}

$users = new UserRepository($pdo);
$admin = $users->create($issuer, 'recipe-admin', 'recipe', 'Recipe administrator');
$users->setLocale($admin->id, 'en');
$fixtures = [];
foreach (['recipe-a' => 'BE', 'recipe-b' => 'NL'] as $subject => $country) {
    $id = $users->create($issuer, $subject, 'recipe', $subject)->id;
    $users->setLocale($id, 'en');
    $meters = new MeterRepository($pdo, $id);
    $fixtures[$subject] = [
        'id' => $id,
        'meters' => [
            'electricity' => $meters->insert(new Meter(0, 'electricity', "$subject electricity")),
            'gas' => $meters->insert(new Meter(0, 'gas', "$subject gas")),
            'water' => $meters->insert(new Meter(0, 'water', "$subject water")),
        ],
        'battery' => (new BatteryRepository($pdo, $id))->insert(new Battery(
            0, 'Recipe', "$subject battery", 10.0, new DateTimeImmutable('2025-01-01'),
        )),
        'tariff' => (new TariffRepository($pdo, $id, false))->saveGrid(
            'electricity', "$subject tariff", new DateTimeImmutable('2025-01-01'), null,
            [['key' => 'energy', 'amount' => 0.1, 'kind' => 'energy_flat', 'label' => 'Energy']],
            country: $country,
            pricingMode: 'indexed_monthly',
        ),
        'token' => (new ApiTokenRepository($pdo))->create($id, "$subject token"),
    ];
}

echo json_encode($fixtures, JSON_THROW_ON_ERROR);
