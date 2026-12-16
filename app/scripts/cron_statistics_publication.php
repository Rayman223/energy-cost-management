<?php

declare(strict_types=1);

use App\Domain\StatisticsPublicationPeriod;
use App\Infrastructure\Database;
use App\Repository\StatisticsPublicationRepository;
use App\Repository\StatisticsRepository;
use App\Service\StatisticsPublisher;
use App\Support\Dates;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$now = Dates::nowUtc();
if (!StatisticsPublicationPeriod::isPublicationSlot($now)) {
    exit(0);
}

try {
    $config = require __DIR__ . '/../bootstrap.php';
    $pdo = (new Database($config['database']))->pdo();
    $publisher = new StatisticsPublisher(new StatisticsRepository($pdo), new StatisticsPublicationRepository($pdo));
    echo $publisher->publish($now) ? "Statistics publication saved.\n" : "No statistics publication due.\n";
} catch (Throwable) {
    fwrite(STDERR, "Statistics publication failed.\n");
    exit(1);
}
