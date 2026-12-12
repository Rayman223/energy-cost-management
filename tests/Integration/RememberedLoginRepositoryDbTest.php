<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\ConfigLoader;
use App\Repository\RememberedLoginRepository;
use App\Repository\UserRepository;
use App\Security\AuthGuard;
use App\Security\AuthSession;
use App\Security\RememberedLogin;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class RememberedLoginRepositoryDbTest extends DatabaseTestCase
{
    private UserRepository $users;
    private RememberedLoginRepository $tokens;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new UserRepository($this->pdo());
        $this->tokens = new RememberedLoginRepository($this->pdo());
        $this->userId = $this->users->create('https://issuer.test', 'remember-test', 'test', 'Remember test')->id;
    }

    protected function clean(): void
    {
        $this->pdo()->exec("DELETE FROM users WHERE oidc_iss = 'https://issuer.test' AND oidc_sub = 'remember-test'");
    }

    public function testRevokingOneBrowserLeavesTheOtherSignedIn(): void
    {
        $first = hash('sha256', 'first browser');
        $second = hash('sha256', 'second browser');
        $this->tokens->create($this->userId, $first, time() + 600);
        $this->tokens->create($this->userId, $second, time() + 600);

        self::assertSame($this->userId, $this->tokens->activeUserId($first));
        self::assertNull($this->tokens->activeUserId(hash('sha256', 'unknown browser')));

        $this->tokens->revoke($first);
        $this->tokens->revoke($first);

        self::assertNull($this->tokens->activeUserId($first));
        self::assertSame($this->userId, $this->tokens->activeUserId($second));
    }

    public function testExpiryIsEnforcedBeforeCleanup(): void
    {
        $expired = hash('sha256', 'expired');
        $active = hash('sha256', 'active');
        $this->tokens->create($this->userId, $expired, time() - 60);
        $this->tokens->create($this->userId, $active, time() + 600);

        self::assertNull($this->tokens->activeUserId($expired));
        $this->tokens->deleteExpired();

        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM remembered_logins WHERE user_id = ' . $this->userId)->fetchColumn());
        self::assertSame($this->userId, $this->tokens->activeUserId($active));
    }

    public function testBlockedAndDeletedAccountsCannotRestoreSessions(): void
    {
        $hash = hash('sha256', 'blocked');
        $this->tokens->create($this->userId, $hash, time() + 600);

        $this->users->setStatus($this->userId, 'blocked');
        self::assertNull($this->tokens->activeUserId($hash));

        $this->clean();
        self::assertNull($this->tokens->activeUserId($hash));
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM remembered_logins WHERE user_id = ' . $this->userId)->fetchColumn());
    }

    #[BackupGlobals(true)]
    public function testRevocationEndsAllPhpSessionsFromTheSameRememberedLogin(): void
    {
        $config = $this->testConfig();
        $hash = hash('sha256', 'restored browser');
        $otherHash = hash('sha256', 'another browser');
        $this->tokens->create($this->userId, $hash, time() + 600);
        $this->tokens->create($this->userId, $otherHash, time() + 600);

        AuthSession::login($this->userId, $hash);
        self::assertSame($this->userId, AuthGuard::sessionUserId($config));

        // The browser signs out in another PHP session associated with this grant.
        $this->tokens->revoke($hash);
        self::assertNull(AuthGuard::sessionUserId($config));
        self::assertNull(AuthSession::userId());

        AuthSession::login($this->userId, $otherHash);
        self::assertSame($this->userId, AuthGuard::sessionUserId($config));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLogoutRevokesBothSessionAndCookieWhenTheyReferToDifferentLogins(): void
    {
        $sessionHash = hash('sha256', 'restored browser');
        $currentCookie = str_repeat('a', 64);
        $cookieHash = hash('sha256', $currentCookie);
        $otherHash = hash('sha256', 'another browser');
        foreach ([$sessionHash, $cookieHash, $otherHash] as $hash) {
            $this->tokens->create($this->userId, $hash, time() + 600);
        }

        AuthSession::login($this->userId, $sessionHash);
        $_COOKIE[RememberedLogin::COOKIE] = $currentCookie;
        RememberedLogin::revoke($this->testConfig());

        self::assertNull($this->tokens->activeUserId($sessionHash));
        self::assertNull($this->tokens->activeUserId($cookieHash));
        self::assertSame($this->userId, $this->tokens->activeUserId($otherHash));
    }

    /** @return array<string, mixed> */
    private function testConfig(): array
    {
        $configDir = \dirname(__DIR__, 2) . '/app/config';
        $config = ConfigLoader::load($configDir . '/config.php', $configDir . '/config.local.php');
        $config['database']['name'] = self::testDatabaseName($config['database']['name']);

        return $config;
    }
}
