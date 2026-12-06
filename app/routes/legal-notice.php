<?php

declare(strict_types=1);

use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\View\LegalPage;

try {
    $config = require __DIR__ . '/../bootstrap.php';
} catch (\Throwable $e) {
    ServerError::sendUnavailable($e, 'legal-notice/bootstrap');

    return;
}

SecurityHeaders::send($config);

echo LegalPage::render($config, 'legal-notice');
