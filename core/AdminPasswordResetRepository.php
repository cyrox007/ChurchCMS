<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * SQL-адаптер предметного хранилища восстановления пароля.
 */
final class AdminPasswordResetRepository implements AdminPasswordResetStore
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public static function fromDatabase(): self
    {
        return new self(
            DatabaseManager::getInstance()->connection(),
        );
    }

    public function findActiveUserByEmail(string $email): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, display_name, email
             FROM admin_users
             WHERE LOWER(email) = LOWER(:email)
               AND status = :status
             LIMIT 1'
        );
        $statement->execute([
            'email' => $email,
            'status' => 'active',
        ]);
        $user = $statement->fetch();

        return is_array($user) ? $user : null;
    }

    public function issueToken(
        int $userId,
        string $tokenHash,
        string $createdAt,
        string $expiresAt,
    ): void {
        $this->transaction(function () use (
            $userId,
            $tokenHash,
            $createdAt,
            $expiresAt,
        ): void {
            $invalidate = $this->pdo->prepare(
                'UPDATE admin_password_resets
                 SET used_at = :used_at
                 WHERE user_id = :user_id
                   AND used_at IS NULL'
            );
            $invalidate->execute([
                'used_at' => $createdAt,
                'user_id' => $userId,
            ]);

            $insert = $this->pdo->prepare(
                'INSERT INTO admin_password_resets (
                    user_id,
                    token_hash,
                    expires_at,
                    used_at,
                    created_at
                 ) VALUES (
                    :user_id,
                    :token_hash,
                    :expires_at,
                    NULL,
                    :created_at
                 )'
            );
            $insert->execute([
                'user_id' => $userId,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'created_at' => $createdAt,
            ]);
        });
    }

    public function tokenIsValid(string $tokenHash, string $now): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1
             FROM admin_password_resets r
             INNER JOIN admin_users u
                ON u.id = r.user_id
             WHERE r.token_hash = :token_hash
               AND r.used_at IS NULL
               AND r.expires_at > :now
               AND u.status = :status
             LIMIT 1'
        );
        $statement->execute([
            'token_hash' => $tokenHash,
            'now' => $now,
            'status' => 'active',
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function invalidateTokenHash(
        string $tokenHash,
        string $usedAt,
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE admin_password_resets
             SET used_at = :used_at
             WHERE token_hash = :token_hash
               AND used_at IS NULL'
        );
        $statement->execute([
            'used_at' => $usedAt,
            'token_hash' => $tokenHash,
        ]);
    }

    public function resetPassword(
        string $tokenHash,
        string $now,
        callable $passwordHashFactory,
    ): void {
        $this->transaction(function () use (
            $tokenHash,
            $now,
            $passwordHashFactory,
        ): void {
            $statement = $this->pdo->prepare(
                'SELECT
                    r.id AS reset_id,
                    r.user_id,
                    u.password_hash,
                    u.auth_version
                 FROM admin_password_resets r
                 INNER JOIN admin_users u
                    ON u.id = r.user_id
                 WHERE r.token_hash = :token_hash
                   AND r.used_at IS NULL
                   AND r.expires_at > :now
                   AND u.status = :status
                 LIMIT 1
                 FOR UPDATE'
            );
            $statement->execute([
                'token_hash' => $tokenHash,
                'now' => $now,
                'status' => 'active',
            ]);
            $row = $statement->fetch();

            if (!is_array($row)) {
                throw new InvalidArgumentException(
                    'Ссылка восстановления недействительна или истекла.'
                );
            }

            $passwordHash = $passwordHashFactory(
                (string) $row['password_hash'],
            );
            if ($passwordHash === '') {
                throw new RuntimeException(
                    'Не удалось безопасно подготовить новый пароль.'
                );
            }

            $updatedAt = gmdate('Y-m-d H:i:s');
            $newVersion = max(
                1,
                (int) $row['auth_version'] + 1,
            );

            $updateUser = $this->pdo->prepare(
                'UPDATE admin_users
                 SET password_hash = :password_hash,
                     auth_version = :auth_version,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $updateUser->execute([
                'password_hash' => $passwordHash,
                'auth_version' => $newVersion,
                'updated_at' => $updatedAt,
                'id' => (int) $row['user_id'],
            ]);

            $consume = $this->pdo->prepare(
                'UPDATE admin_password_resets
                 SET used_at = :used_at
                 WHERE id = :id
                   AND used_at IS NULL'
            );
            $consume->execute([
                'used_at' => $updatedAt,
                'id' => (int) $row['reset_id'],
            ]);

            if ($consume->rowCount() !== 1) {
                throw new RuntimeException(
                    'Reset-токен уже был использован.'
                );
            }

            $invalidate = $this->pdo->prepare(
                'UPDATE admin_password_resets
                 SET used_at = :used_at
                 WHERE user_id = :user_id
                   AND used_at IS NULL'
            );
            $invalidate->execute([
                'used_at' => $updatedAt,
                'user_id' => (int) $row['user_id'],
            ]);
        });
    }

    private function transaction(callable $operation): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();

        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $operation();

            if ($ownsTransaction) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Throwable $error) {
            if (
                $ownsTransaction
                && $this->pdo->inTransaction()
            ) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }
}
