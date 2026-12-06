<?php

declare(strict_types=1);

use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\Seo\RobotsTxt;

/**
 * `/robots.txt` (#84) — généré plutôt que statique : son contenu dépend du mode
 * d'authentification (une instance auto-hébergée doit répondre `Disallow: /`)
 * et la ligne `Sitemap:` exige une URL absolue, donc l'origine configurée.
 *
 * Volontairement sans garde d'accès : c'est précisément le fichier qui déclare
 * ce qui ne doit pas être exploré, il doit rester lisible par un robot.
 */

try {
    $config = require __DIR__ . '/../bootstrap.php';
} catch (\Throwable $e) {
    ServerError::sendUnavailable($e, 'robots/bootstrap');

    return;
}

SecurityHeaders::send($config);

header('Content-Type: text/plain; charset=utf-8');
echo RobotsTxt::render($config);
