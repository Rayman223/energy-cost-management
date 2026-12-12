<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\JsonResponse;
use App\Http\ServerError;
use App\Infrastructure\Database;

/**
 * Garde d'accès unifié.
 *
 * - OIDC désactivé : comportement historique (allowlist IP + Basic Auth) via
 *   {@see WebAccessGuard::protect()} — strictement non-cassant.
 * - OIDC activé : allowlist IP conservée, puis exige une session authentifiée ;
 *   sinon redirection vers la page de connexion /login (HTML) ou 401 JSON.
 *
 * @phpstan-param array<string, mixed> $config
 */
final class AuthGuard
{
    /**
     * Fenêtre (secondes) pendant laquelle le statut du compte est considéré
     * vérifié sans nouveau SELECT.
     */
    private const STATUS_CHECK_TTL = 60;

    /** Clé de session : horodatage de la dernière vérification « compte actif ». */
    public const STATUS_CHECK_KEY = 'account_status_checked_at';

    /**
     * Indique si l'authentification OpenID Connect est active dans la config.
     * Source unique du prédicat, réutilisée par les pages pour n'exposer les
     * éléments propres au mode OIDC (landing publique, bouton de déconnexion)
     * que lorsqu'il est réellement activé.
     *
     * @param array<string, mixed> $config
     */
    public static function isOidcEnabled(array $config): bool
    {
        $oidc = $config['oidc'] ?? [];

        return is_array($oidc) && ($oidc['enabled'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $config Configuration complète de l'application.
     */
    public static function protect(array $config, bool $jsonResponse = false): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }

        $security = $config['web_security'] ?? [];
        if (!is_array($security)) {
            $security = [];
        }

        if (self::isOidcEnabled($config) === false) {
            WebAccessGuard::protect($security, $jsonResponse);

            return;
        }

        WebAccessGuard::enforceIp($security, $jsonResponse);

        $userId = $jsonResponse ? self::sessionUserId($config) : self::browserUserId($config);
        if ($userId !== null) {
            if (AuthSession::rememberedLoginHash() === null) {
                self::enforceActiveAccount($config, $userId, $jsonResponse);
            }

            return;
        }

        self::requireLogin($jsonResponse);
    }

    /**
     * La restauration démarre lors d'une navigation. Les actions et l'API
     * continuent de s'appuyer sur la session PHP déjà authentifiée.
     *
     * @param array<string, mixed> $config
     */
    public static function browserUserId(array $config): ?int
    {
        $userId = self::sessionUserId($config);
        if ($userId !== null || AuthSession::rememberedLoginHash() !== null
            || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        ) {
            return $userId;
        }

        return RememberedLogin::restore($config);
    }

    /** @param array<string, mixed> $config */
    public static function sessionUserId(array $config): ?int
    {
        $userId = AuthSession::userId();
        $hash = AuthSession::rememberedLoginHash();
        if ($userId === null || $hash === null) {
            return $userId;
        }

        try {
            if (RememberedLogin::activeUserId($config, $hash) === $userId) {
                return $userId;
            }
        } catch (\Throwable $e) {
            ServerError::log($e, 'auth/remembered-login/session');

            return null;
        }

        AuthSession::logout();

        return null;
    }

    /**
     * Révoque la session d'un compte bloqué ou supprimé à la première
     * vérification réussie après expiration du cache.
     *
     * @param array<string, mixed> $config
     */
    private static function enforceActiveAccount(array $config, int $userId, bool $jsonResponse): void
    {
        $database = $config['database'] ?? null;
        if (!is_array($database)) {
            return;
        }

        $loadStatus = static function () use ($database, $userId): mixed {
            $stmt = (new Database($database))->pdo()->prepare('SELECT status FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $userId]);

            return $stmt->fetchColumn();
        };

        if (self::canKeepSession($_SESSION, time(), $loadStatus)) {
            return;
        }

        // Bloqué ou disparu : on ferme la session et on exige une reconnexion.
        AuthSession::logout();
        self::requireLogin($jsonResponse);
    }

    /**
     * @param array<string, mixed> $session
     * @param callable(): mixed $loadStatus
     */
    private static function canKeepSession(array &$session, int $now, callable $loadStatus): bool
    {
        $checkedAt = $session[self::STATUS_CHECK_KEY] ?? null;
        if (is_int($checkedAt) && $checkedAt <= $now && ($now - $checkedAt) < self::STATUS_CHECK_TTL) {
            return true;
        }

        try {
            $status = $loadStatus();
        } catch (\Throwable) {
            // Conserve la session existante. Le cache reste expiré pour que
            // la prochaine requête protégée retente la vérification.
            return true;
        }

        if ($status !== 'active') {
            return false;
        }

        $session[self::STATUS_CHECK_KEY] = $now;

        return true;
    }

    private static function requireLogin(bool $jsonResponse): void
    {
        if ($jsonResponse) {
            JsonResponse::error('Authentication required', 401)->send();
            exit;
        }

        // Page de connexion brandée (bouton fournisseur) plutôt que la route
        // /auth/login qui rebondit immédiatement vers l'IdP.
        $next = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $target = WebAccessGuard::basePath() . '/login?next=' . urlencode($next);

        header('Location: ' . $target, true, 302);
        exit;
    }
}
