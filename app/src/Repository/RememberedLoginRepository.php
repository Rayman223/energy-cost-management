<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class RememberedLoginRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(int $userId, string $hash, int $expiresAt): void
    {
        $this->pdo->prepare(
            'INSERT INTO remembered_logins (token_hash, user_id, expires_at) VALUES (?, ?, ?)'
        )->execute([$hash, $userId, gmdate('Y-m-d H:i:s', $expiresAt)]);
    }

    public function activeUserId(string $hash): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.user_id FROM remembered_logins r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.expires_at > UTC_TIMESTAMP() AND u.status = 'active'"
        );
        $stmt->execute([$hash]);
        $userId = $stmt->fetchColumn();

        return $userId === false ? null : (int) $userId;
    }

    public function revoke(string $hash, ?string $otherHash = null): void
    {
        $this->pdo->prepare('DELETE FROM remembered_logins WHERE token_hash IN (?, ?)')->execute([$hash, $otherHash]);
    }

    public function deleteExpired(): void
    {
        $this->pdo->exec('DELETE FROM remembered_logins WHERE expires_at <= UTC_TIMESTAMP()');
    }
}
