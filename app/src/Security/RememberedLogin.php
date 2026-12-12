<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\ServerError;
use App\Infrastructure\Database;
use App\Repository\RememberedLoginRepository;
use PDO;
use RuntimeException;
use Throwable;

final class RememberedLogin
{
    public const COOKIE = 'energy_remember_login';
    private const LIFETIME_SECONDS = 30 * 24 * 60 * 60;

    public static function replace(PDO $pdo, int $userId, bool $enabled): ?string
    {
        if (!Session::isHttps()) {
            return null;
        }

        $tokens = new RememberedLoginRepository($pdo);
        $cookieHash = self::cookieHash();
        $previousHash = AuthSession::rememberedLoginHash() ?? $cookieHash;

        try {
            if ($previousHash !== null) {
                $tokens->revoke($previousHash, $cookieHash);
            }
            if ($enabled) {
                $token = bin2hex(random_bytes(32));
                $hash = hash('sha256', $token);
                $expiresAt = time() + self::LIFETIME_SECONDS;
                $tokens->deleteExpired();
                $tokens->create($userId, $hash, $expiresAt);
                if (!self::sendCookie($token, $expiresAt)) {
                    $tokens->revoke($hash);
                    throw new RuntimeException('Could not send remembered login cookie.');
                }

                return $hash;
            }
        } catch (Throwable $e) {
            ServerError::log($e, 'auth/remembered-login/issue');
        }

        if (isset($_COOKIE[self::COOKIE])) {
            self::sendCookie('', 1);
        }

        return null;
    }

    /** @param array<string, mixed> $config */
    public static function restore(array $config): ?int
    {
        if (!Session::isHttps() || !isset($_COOKIE[self::COOKIE])) {
            return null;
        }

        $hash = self::cookieHash();
        $userId = null;
        if ($hash !== null) {
            try {
                $userId = self::activeUserId($config, $hash);
            } catch (Throwable $e) {
                ServerError::log($e, 'auth/remembered-login/restore');

                return null;
            }
        }
        if ($userId === null) {
            self::sendCookie('', 1);

            return null;
        }

        AuthSession::login($userId, $hash);

        return $userId;
    }

    /** @param array<string, mixed> $config */
    public static function activeUserId(array $config, string $hash): ?int
    {
        return self::repository($config)->activeUserId($hash);
    }

    /** @param array<string, mixed> $config */
    public static function revoke(array $config): void
    {
        // Des réponses concurrentes peuvent désynchroniser les deux cookies.
        $cookieHash = self::cookieHash();
        $hash = AuthSession::rememberedLoginHash() ?? $cookieHash;
        if ($hash !== null) {
            self::repository($config)->revoke($hash, $cookieHash);
        }
        if (isset($_COOKIE[self::COOKIE])) {
            self::sendCookie('', 1);
        }
    }

    private static function cookieHash(): ?string
    {
        $token = $_COOKIE[self::COOKIE] ?? null;

        return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1
            ? hash('sha256', $token)
            : null;
    }

    private static function sendCookie(string $token, int $expiresAt): bool
    {
        return setcookie(self::COOKIE, $token, [
            'expires' => $expiresAt,
            'path' => WebAccessGuard::appRootPath() . '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** @param array<string, mixed> $config */
    private static function repository(array $config): RememberedLoginRepository
    {
        $database = $config['database'] ?? null;
        if (!is_array($database)) {
            throw new RuntimeException('Database configuration missing.');
        }

        return new RememberedLoginRepository((new Database($database))->pdo());
    }
}
