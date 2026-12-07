<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Security\AuthGuard;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class AuthGuardTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testBlockedAccountLosesAccessWhenCacheExpires(): void
    {
        $session = [AuthGuard::STATUS_CHECK_KEY => self::NOW - 59];
        $loadStatus = static fn (): string => 'blocked';

        self::assertTrue(self::canKeepSession($session, self::NOW, $loadStatus));
        self::assertSame(self::NOW - 59, $session[AuthGuard::STATUS_CHECK_KEY]);
        self::assertFalse(self::canKeepSession($session, self::NOW + 1, $loadStatus));
    }

    public function testDatabaseFailureKeepsSessionAndRetriesOnNextRequest(): void
    {
        $session = [AuthGuard::STATUS_CHECK_KEY => self::NOW - 60];
        $loadStatus = static function (): never {
            throw new PDOException('Synthetic connection failure');
        };

        self::assertTrue(self::canKeepSession($session, self::NOW, $loadStatus));
        self::assertSame(self::NOW - 60, $session[AuthGuard::STATUS_CHECK_KEY]);
        self::assertFalse(self::canKeepSession($session, self::NOW + 1, static fn (): string => 'blocked'));
    }

    public function testMissingAccountLosesAccess(): void
    {
        $session = [];

        self::assertFalse(self::canKeepSession($session, self::NOW, static fn (): false => false));
        self::assertArrayNotHasKey(AuthGuard::STATUS_CHECK_KEY, $session);
    }

    #[DataProvider('invalidTimestamps')]
    public function testInvalidCacheTimestampIsReplacedAfterSuccessfulCheck(int|string|null $checkedAt): void
    {
        $session = [AuthGuard::STATUS_CHECK_KEY => $checkedAt];

        self::assertTrue(self::canKeepSession($session, self::NOW, static fn (): string => 'active'));
        self::assertSame(self::NOW, $session[AuthGuard::STATUS_CHECK_KEY]);
    }

    public static function invalidTimestamps(): iterable
    {
        yield 'never checked' => [null];
        yield 'not an integer' => [(string) self::NOW];
        yield 'future' => [self::NOW + 1];
    }

    /** @param array<string, mixed> $session */
    private static function canKeepSession(array &$session, int $now, callable $loadStatus): bool
    {
        $check = new ReflectionMethod(AuthGuard::class, 'canKeepSession')->getClosure();

        return $check($session, $now, $loadStatus);
    }
}
