<?php

declare(strict_types=1);

namespace App\Security\Oidc;

/**
 * État transitoire qu'une connexion OpenID Connect laisse en session.
 *
 * La lib mémorise le `code_verifier` PKCE en session le temps de l'aller-retour
 * vers l'IdP — mais ne l'efface jamais ensuite : `unsetCodeVerifier()` existe
 * dans jumbojett et n'y est appelé nulle part. Le verifier d'un fournisseur
 * survit donc à sa propre connexion et contamine le flux suivant : la lib
 * l'envoie au token endpoint dès qu'une méthode de challenge est configurée,
 * même quand elle n'a joint aucun `code_challenge` à la demande d'autorisation
 * (cas d'un IdP qui ne déclare pas PKCE dans sa découverte). L'IdP reçoit alors
 * un verifier sans challenge et refuse l'échange — « Code challenge failed »
 * côté Discord, après une connexion Google, dans #25.
 *
 * On repart donc d'un état propre à chaque initiation.
 */
final class OidcSessionState
{
    /** Clé de session où la lib mémorise le `code_verifier` PKCE. */
    public const CODE_VERIFIER_KEY = 'openid_connect_code_verifier';
    private const REMEMBER_LOGIN_KEY = 'auth_oidc_remember_login';
    private const PENDING_LOGIN_KEY = 'auth_oidc_pending_login';

    /**
     * Oublie le `code_verifier` d'un flux antérieur. À n'appeler qu'à
     * l'**initiation** : au callback, le verifier de la demande en cours est
     * indispensable à l'échange du code.
     */
    public static function forgetCodeVerifier(): void
    {
        unset($_SESSION[self::CODE_VERIFIER_KEY]);
    }

    public static function setRememberLogin(bool $remember): void
    {
        $_SESSION[self::REMEMBER_LOGIN_KEY] = $remember;
    }

    public static function takeRememberLogin(): bool
    {
        $remember = ($_SESSION[self::REMEMBER_LOGIN_KEY] ?? false) === true;
        unset($_SESSION[self::REMEMBER_LOGIN_KEY]);

        return $remember;
    }

    public static function prepareLogin(string $provider, string $next, bool $remember): string
    {
        $nonce = bin2hex(random_bytes(16));
        $_SESSION[self::PENDING_LOGIN_KEY] = [
            'nonce' => $nonce,
            'provider' => $provider,
            'next' => $next,
            'remember' => $remember,
        ];

        return $nonce;
    }

    /** @return array{provider: string, next: string, remember: bool}|null */
    public static function takePendingLogin(mixed $nonce): ?array
    {
        $pending = $_SESSION[self::PENDING_LOGIN_KEY] ?? null;
        if (!is_string($nonce) || !is_array($pending)
            || !is_string($pending['nonce'] ?? null) || !hash_equals($pending['nonce'], $nonce)
            || !is_string($pending['provider'] ?? null) || !is_string($pending['next'] ?? null)
            || !is_bool($pending['remember'] ?? null)
        ) {
            return null;
        }

        unset($_SESSION[self::PENDING_LOGIN_KEY]);

        return ['provider' => $pending['provider'], 'next' => $pending['next'], 'remember' => $pending['remember']];
    }

    public static function forgetLogin(): void
    {
        unset(
            $_SESSION[self::PENDING_LOGIN_KEY],
            $_SESSION[self::REMEMBER_LOGIN_KEY],
            $_SESSION['auth_oidc_provider'],
            $_SESSION['auth_next'],
            $_SESSION['auth_link_user_id'],
        );
    }
}
