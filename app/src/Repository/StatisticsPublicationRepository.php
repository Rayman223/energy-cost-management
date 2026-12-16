<?php

declare(strict_types=1);

namespace App\Repository;

use App\Domain\StatisticsPublicationCell;
use App\Support\Dates;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final readonly class StatisticsPublicationRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function atomically(callable $operation, bool $consistentSnapshot = false): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($consistentSnapshot) {
            if (!$ownsTransaction) {
                throw new RuntimeException('Statistics publication cannot use an existing transaction.');
            }
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction) {
                $this->rollBackIfActive();
            }
            throw $exception;
        }
    }

    private function rollBackIfActive(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** Publication et retrait prennent ce verrou avant de lire ou modifier les contributions. */
    public function lock(): string
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('Statistics publication requires a database transaction.');
        }
        $firstMonth = $this->pdo->query('SELECT first_month FROM statistics_publication_start WHERE id = 1 FOR UPDATE')
            ->fetchColumn();

        if (!is_string($firstMonth)) {
            throw new RuntimeException('Statistics publication start is missing.');
        }
        return $firstMonth;
    }

    /** À appeler dans la transaction qui enregistre le retrait ou l’effacement. */
    public function suppressFor(int $userId): void
    {
        $this->lock();
        $this->pdo->prepare(
            'UPDATE statistics_subjects s
             JOIN statistics_publication_members m ON m.subject_key = s.subject_key
             JOIN statistics_publication_cells c ON c.id = m.cell_id
             JOIN statistics_publication_cells related
               ON related.month_start = c.month_start AND related.group_key = c.group_key
             SET related.payload = NULL
             WHERE s.user_id = :user_id AND related.payload IS NOT NULL'
        )->execute(['user_id' => $userId]);
    }

    /** @return array<int, string> */
    public function subjects(): array
    {
        $subjects = [];
        foreach ($this->pdo->query('SELECT user_id, subject_key FROM statistics_subjects') as $row) {
            $subjects[(int) $row['user_id']] = (string) $row['subject_key'];
        }
        return $subjects;
    }

    /**
     * Les références masquées restent comparables. Une cohorte incomplète
     * laisse sa clé présente avec une référence invalide.
     *
     * @return array<string, list<string>|null>
     */
    public function previousCohorts(): array
    {
        $rows = $this->pdo->query(
            'WITH latest AS (
                 SELECT cell_key, MAX(month_start) AS month_start
                 FROM statistics_publication_cells GROUP BY cell_key
             )
             SELECT c.cell_key, c.member_count, m.subject_key
             FROM latest l
             JOIN statistics_publication_cells c ON c.cell_key = l.cell_key AND c.month_start = l.month_start
             LEFT JOIN statistics_publication_members m ON m.cell_id = c.id'
        );
        $members = [];
        $counts = [];
        foreach ($rows as $row) {
            $key = (string) $row['cell_key'];
            $counts[$key] = (int) $row['member_count'];
            if (is_string($row['subject_key'])) {
                $members[$key][] = $row['subject_key'];
            }
        }

        $cohorts = [];
        foreach ($counts as $key => $count) {
            $cohort = $members[$key] ?? [];
            $cohorts[$key] = count($cohort) === $count ? $cohort : null;
        }
        return $cohorts;
    }

    public function hasPublicationAtOrAfter(string $month): bool
    {
        $query = $this->pdo->prepare('SELECT 1 FROM statistics_publications WHERE month_start >= :month LIMIT 1');
        $query->execute(['month' => $month]);

        return $query->fetchColumn() !== false;
    }

    /**
     * @param list<array{cell: StatisticsPublicationCell, users: list<int>}> $cells
     * @param array<int, string> $subjects
     */
    public function insert(string $month, DateTimeImmutable $now, array $cells, array $subjects): void
    {
        $this->pdo->prepare(
            'INSERT INTO statistics_publications (month_start, published_at) VALUES (:month, :published)'
        )->execute(['month' => $month, 'published' => Dates::toDbString($now)]);

        $addSubject = $this->pdo->prepare(
            'INSERT INTO statistics_subjects (user_id, subject_key) VALUES (:user, :subject)'
        );
        $addCell = $this->pdo->prepare(
            'INSERT INTO statistics_publication_cells (month_start, cell_key, group_key, kind, member_count, payload)
             VALUES (:month, :cell, :group_key, :kind, :count, :payload)'
        );

        foreach ($cells as ['cell' => $cell, 'users' => $users]) {
            $addCell->execute([
                'month' => $month,
                'cell' => $cell->key,
                'group_key' => $cell->group,
                'kind' => $cell->kind,
                'count' => count($users),
                'payload' => json_encode($cell->payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ]);
            $cellId = $this->pdo->lastInsertId();

            foreach (array_chunk($users, 250) as $batch) {
                $params = [];
                foreach ($batch as $user) {
                    if (!isset($subjects[$user])) {
                        $subjects[$user] = bin2hex(random_bytes(16));
                        $addSubject->execute(['user' => $user, 'subject' => $subjects[$user]]);
                    }
                    $params[] = $cellId;
                    $params[] = $subjects[$user];
                }
                $placeholders = implode(', ', array_fill(0, count($batch), '(?, ?)'));
                $this->pdo->prepare(
                    'INSERT INTO statistics_publication_members (cell_id, subject_key) VALUES ' . $placeholders
                )->execute($params);
            }
        }
    }

    /**
     * Lecture cohérente du lot courant et des points d’électricité des onze mois précédents.
     *
     * @return list<array<string, mixed>>
     */
    public function read(DateTimeImmutable $month, DateTimeImmutable $now): array
    {
        $query = $this->pdo->prepare(
            "SELECT p.month_start, p.published_at, c.kind, c.payload
             FROM statistics_publications p
             LEFT JOIN statistics_publication_cells c ON c.month_start = p.month_start
                AND (p.month_start = :current_cells OR (c.kind = 'electricity' AND c.payload IS NOT NULL))
             WHERE p.month_start BETWEEN :from_month AND :current_month AND p.published_at <= :now
             ORDER BY p.month_start, c.cell_key"
        );
        $date = $month->format('Y-m-d');
        $query->execute([
            'current_cells' => $date,
            'from_month' => $month->modify('-11 months')->format('Y-m-d'),
            'current_month' => $date,
            'now' => Dates::toDbString($now),
        ]);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
