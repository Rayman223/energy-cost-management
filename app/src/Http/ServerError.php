<?php

declare(strict_types=1);

namespace App\Http;

use Throwable;

final class ServerError
{
    public static function log(Throwable $exception, string $context): string
    {
        try {
            $reference = bin2hex(random_bytes(8));
        } catch (\Random\RandomException) {
            $reference = uniqid('', true);
        }

        $message = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $exception->getMessage()) ?? '';
        error_log(sprintf('[%s] request_id=%s %s: %s', $context, $reference, $exception::class, trim($message)));

        return $reference;
    }

    public static function json(Throwable $exception, string $context, int $status): JsonResponse
    {
        return new JsonResponse([
            'ok' => false,
            'error' => $status === 503 ? 'Service unavailable' : 'Internal server error',
            'request_id' => self::log($exception, $context),
        ], $status);
    }

    public static function sendUnavailable(Throwable $exception, string $context): void
    {
        if (class_exists(SecurityHeaders::class)) {
            SecurityHeaders::send();
        }

        self::sendText($exception, $context, 503);
    }

    public static function sendText(Throwable $exception, string $context, int $status): void
    {
        self::log($exception, $context);
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $status === 503 ? 'Service temporairement indisponible.' : 'Une erreur est survenue. Veuillez réessayer.';
    }
}
