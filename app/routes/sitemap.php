<?php

declare(strict_types=1);

use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\Infrastructure\Database;
use App\Repository\Contract\StatisticsRepositoryInterface;
use App\Security\AuthGuard;
use App\Security\WebAccessGuard;
use App\Seo\Sitemap;
use App\Service\StatisticsService;

/**
 * `/sitemap.xml` (#84).
 *
 * Généré : les URLs sont absolues (spécification sitemaps.org), déclinées par
 * locale, et la liste des variantes `/stats?country=…` dépend des pays dont les
 * agrégats franchissent réellement le seuil d'anonymat.
 *
 * Deux garde-fous repris de `/stats` :
 *  - **404 si OIDC est désactivé** : l'instance est alors entièrement privée,
 *    publier sa carte n'aurait aucun sens (et `robots.txt` y répond déjà
 *    `Disallow: /`).
 *  - **allowlist IP** appliquée même en mode public, comme sur toute page.
 *
 * La base injoignable ne fait pas échouer la réponse : le sitemap se réduit
 * alors aux pages permanentes. Un moteur préfère une carte partielle à une 500.
 */

try {
    $config = require __DIR__ . '/../bootstrap.php';
} catch (\Throwable $e) {
    ServerError::sendUnavailable($e, 'sitemap/bootstrap');

    return;
}

SecurityHeaders::send($config);

if (!AuthGuard::isOidcEnabled($config)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';

    return;
}

WebAccessGuard::enforceIp($config['web_security'] ?? []);

/** @var list<string> $countries Pays dont les agrégats sont publiés. */
$countries = [];
try {
    $pdo = (new Database($config['database']))->pdo();
    $countries = array_values(array_filter(
        StatisticsService::published($pdo)->publishedCountries(),
        static fn (string $country): bool => $country !== StatisticsRepositoryInterface::OTHER_BUCKET,
    ));
} catch (\Throwable $e) {
    ServerError::log($e, 'sitemap/data');
    $countries = [];
}

header('Cache-Control: no-store');
header('Content-Type: application/xml; charset=utf-8');
echo Sitemap::render($config, $countries);
