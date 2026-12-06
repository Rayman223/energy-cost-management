<?php

declare(strict_types=1);

use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\View\ErrorPage;
use App\View\GuidePage;

try {
    $config = require __DIR__ . '/../../bootstrap.php';
} catch (\Throwable $e) {
    ServerError::sendUnavailable($e, 'guides/kwh-price/bootstrap');

    return;
}

// Le calculateur conserve la CSP stricte même si AdSense est activé ailleurs.
SecurityHeaders::send();

// Contenu absent dans toutes les locales : 404 plutôt qu'une page vide.
$html = GuidePage::render($config, 'kwh-price');
if ($html === null) {
    http_response_code(404);
    echo ErrorPage::render($config, 404);

    return;
}

echo $html;
