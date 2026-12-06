<?php

declare(strict_types=1);

/**
 * Front controller — point d'entrée unique de l'application web.
 *
 * Depuis l'issue #106, l'app expose des URLs propres sans extension `.php`
 * (`/account`, `/tariffs`, `/api?action=…`). Le serveur route toute requête
 * non-fichier vers ce script (`try_files $uri $uri/ /index.php` côté Nginx/SWAG,
 * ou `php -S … app/public/index.php` en dev), qui dispatche vers le script de page
 * correspondant dans `app/routes/`.
 *
 * Le routage et ses replis doivent fonctionner même si le bootstrap applicatif
 * échoue. Chaque page requise s'auto-amorce.
 */

// ── Serveur intégré PHP (`php -S`) : servir les fichiers existants tels quels ──
// (assets CSS/JS/images) sans passer par le routeur.
if (PHP_SAPI === 'cli-server') {
    $requested = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    // On ne délègue au serveur intégré que les fichiers statiques existants
    // (assets) ; les `.php` restent routés (parité avec Nginx/FPM en prod).
    if (
        is_string($requested)
        && $requested !== '/'
        && !str_ends_with($requested, '.php')
        && is_file(__DIR__ . $requested)
    ) {
        return false;
    }
}

// Une page web ne doit jamais afficher les diagnostics du moteur PHP.
ini_set('display_errors', '0');

// ── Préfixe de déploiement (sous-répertoire éventuel) ─────────────────────────
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$basePath   = str_ends_with($scriptName, '/index.php')
    ? substr($scriptName, 0, -\strlen('/index.php'))
    : '';
$basePath = rtrim($basePath, '/');

// ── Chemin de route = REQUEST_URI, sans query ni préfixe de déploiement ───────
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '/';
// Retrait du préfixe de déploiement sur une frontière de segment seulement.
if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
    $path = substr($path, \strlen($basePath));
}
$path = '/' . trim($path, '/'); // « /account/ » → « /account » ; « / » → « / »
if ($path === '/') {
    $path = '';                 // racine → tableau de bord
}

/** @var array<string, string> $routes route propre → script dans app/routes/ */
$routes = [
    ''                => 'dashboard.php',
    '/account'        => 'account.php',
    '/admin'          => 'admin.php',
    // Profils de charge (#101) : cible du lien de la notification Unraid.
    '/admin/load-profiles' => 'admin/load-profiles.php',
    '/tariffs'        => 'tariffs.php',
    '/reconciliation' => 'reconciliation.php',
    '/advances'       => 'advances.php',
    '/batteries'      => 'batteries.php',
    '/meters'         => 'meters.php',
    '/meter-readings' => 'meter-readings.php',
    '/stats'          => 'stats.php',
    '/api'            => 'api.php',
    '/api-guide'      => 'api-guide.php',
    '/login'          => 'login.php',
    '/privacy'        => 'privacy.php',
    '/terms'          => 'terms.php',
    '/cookies'        => 'cookies.php',
    '/legal-notice'   => 'legal-notice.php',
    '/support'        => 'support.php',
    '/support/visibility' => 'support-visibility.php',
    '/stripe/webhook' => 'stripe-webhook.php',
    // Guides éditoriaux (#85) : publics et indexables sans condition. Un script
    // par guide, comme les pages légales — le routeur ne fait pas de motif.
    '/guides'                   => 'guides.php',
    '/guides/kwh-price'         => 'guides/kwh-price.php',
    '/guides/meter-reading'     => 'guides/meter-reading.php',
    '/guides/fixed-vs-dynamic'  => 'guides/fixed-vs-dynamic.php',
    '/auth/login'     => 'auth/login.php',
    '/auth/logout'    => 'auth/logout.php',
    // Référencement (#84) : générés, car leur contenu dépend de l'URL canonique
    // configurée, du mode d'authentification et des pays réellement publiés.
    '/robots.txt'     => 'robots.php',
    '/sitemap.xml'    => 'sitemap.php',
];

// En-têtes de sécurité « sûrs » pour les réponses gérées directement par le
// routeur (redirection 308, 404) — les pages routées posent leur CSP complète
// via App\Http\SecurityHeaders. Ces en-têtes restent disponibles sans Composer.
$sendSafeHeaders = static function (): void {
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
};

// ── Compat : anciennes URLs « /xxx.php » → redirection vers « /xxx ». ──────────
// 308 (et non 301) pour **préserver la méthode et le corps** : les clients machine
// de l'API d'ingestion peuvent encore poster sur « /api.php » le temps de migrer
// leur `api_url` vers « /api ».
if (str_ends_with($path, '.php')) {
    $clean = $path === '/index.php' ? '' : substr($path, 0, -4);
    if (isset($routes[$clean])) {
        $sendSafeHeaders();
        header('Location: ' . $basePath . ($clean === '' ? '/' : $clean), true, 308);
        exit;
    }
}

$script = $routes[$path] ?? null;
if ($script === null) {
    $sendSafeHeaders();
    http_response_code(404);

    // Page HTML plutôt qu'un « Not Found » nu (#84) : le code HTTP suffit aux
    // moteurs, pas au visiteur, qui se retrouvait sans le moindre lien de
    // retour. L'indépendance au namespace App\ reste garantie par le try : si
    // le bootstrap échoue (config absente), on retombe sur le texte brut plutôt
    // que d'aggraver une erreur par une autre.
    try {
        $config = require __DIR__ . '/../bootstrap.php';
        echo \App\View\ErrorPage::render($config, 404);
    } catch (\Throwable $e) {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
    }

    exit;
}

// Ces replis doivent rester disponibles même si Composer ne se charge pas.
require_once __DIR__ . '/../src/Http/ServerError.php';
try {
    require __DIR__ . '/../routes/' . $script;
} catch (\Throwable $e) {
    // L'export RGPD écrit le JSON par lots et peut déjà avoir des octets en tampon.
    // Une réponse déjà entamée doit s'interrompre sans recevoir un nouveau corps.
    if (headers_sent() || ($path === '/account' && ($_GET['export'] ?? '') === '1')) {
        throw $e;
    }

    $sendSafeHeaders();
    if ($path === '/api') {
        require_once __DIR__ . '/../src/Http/JsonResponse.php';
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        \App\Http\ServerError::json($e, 'api/response', 500)->send();

        return;
    }

    \App\Http\ServerError::sendText($e, $script, 500);
}
