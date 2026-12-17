<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Предметные операции восстановления пароля администратора.
 */
interface AdminPasswordResetStore
{
    /**
     * @return array{id:int|string,display_name:string,email:string}|null
     */
    public function findActiveUserByEmail(string $email): ?array;

    public function issueToken(
        int $userId,
        string $tokenHash,
        string $createdAt,
        string $expiresAt,
    ): void;

    public function tokenIsValid(string $tokenHash, string $now): bool;

    public function invalidateTokenHash(
        string $tokenHash,
        string $usedAt,
    ): void;

    /**
     * Хранилище блокирует токен и атомарно применяет смену пароля.
     *
     * Функция получает прежний хеш пароля и возвращает новый.
     * Если она выбрасывает исключение, транзакция должна быть отменена.
     *
     * @param callable(string):string $passwordHashFactory
     */
    public function resetPassword(
        string $tokenHash,
        string $now,
        callable $passwordHashFactory,
    ): void;
}
