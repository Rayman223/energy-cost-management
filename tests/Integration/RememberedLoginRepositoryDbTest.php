<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repository\RememberedLoginRepository;
use App\Repository\UserRepository;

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
}
