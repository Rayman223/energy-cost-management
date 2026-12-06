<?php

declare(strict_types=1);

use App\Http\SecurityHeaders;
use App\Http\ServerError;
use App\View\GuidePage;

try {
    $config = require __DIR__ . '/../bootstrap.php';
} catch (\Throwable $e) {
    ServerError::sendUnavailable($e, 'guides/bootstrap');

    return;
}

SecurityHeaders::send($config);

echo GuidePage::index($config);
