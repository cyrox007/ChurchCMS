<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use PDO;

/**
 * SQL-адаптер предметного хранилища учётных записей администраторов.
 */
final class AdminUserRepository implements AdminUserStore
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

    public function findByUsername(string $username): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, public_id, username, password_hash, display_name, email, status, auth_version
             FROM admin_users
             WHERE username = :username
             LIMIT 1'
        );
        $statement->execute(['username' => $username]);
        $user = $statement->fetch();

        return is_array($user) ? $user : null;
    }

    public function findById(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, public_id, username, display_name, email, status, auth_version
             FROM admin_users
             WHERE id = :id
             LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $user = $statement->fetch();

        return is_array($user) ? $user : null;
    }

    public function findCredentials(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT password_hash, auth_version
             FROM admin_users
             WHERE id = :id
             LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $credentials = $statement->fetch();

        return is_array($credentials) ? $credentials : null;
    }

    public function updatePasswordHash(
        int $id,
        string $passwordHash,
        string $updatedAt,
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE admin_users
             SET password_hash = :password_hash,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'password_hash' => $passwordHash,
            'updated_at' => $updatedAt,
            'id' => $id,
        ]);
    }

    public function recordLogin(int $id, string $timestamp): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE admin_users
             SET last_login_at = :last_login_at,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'last_login_at' => $timestamp,
            'updated_at' => $timestamp,
            'id' => $id,
        ]);
    }

    public function updatePassword(
        int $id,
        string $passwordHash,
        int $authVersion,
        string $updatedAt,
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE admin_users
             SET password_hash = :password_hash,
                 auth_version = :auth_version,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'password_hash' => $passwordHash,
            'auth_version' => $authVersion,
            'updated_at' => $updatedAt,
            'id' => $id,
        ]);
    }
}
