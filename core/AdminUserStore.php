<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Предметные операции над учётными записями администраторов.
 */
interface AdminUserStore
{
    /**
     * @return array{
     *     id:int|string,
     *     public_id:string,
     *     username:string,
     *     password_hash:string,
     *     display_name:string,
     *     email:?string,
     *     status:string,
     *     auth_version:int|string|null
     * }|null
     */
    public function findByUsername(string $username): ?array;

    /**
     * @return array{
     *     id:int|string,
     *     public_id:string,
     *     username:string,
     *     display_name:string,
     *     email:?string,
     *     status:string,
     *     auth_version:int|string|null
     * }|null
     */
    public function findById(int $id): ?array;

    /**
     * @return array{password_hash:string,auth_version:int|string|null}|null
     */
    public function findCredentials(int $id): ?array;

    public function updatePasswordHash(
        int $id,
        string $passwordHash,
        string $updatedAt,
    ): void;

    public function recordLogin(int $id, string $timestamp): void;

    public function updatePassword(
        int $id,
        string $passwordHash,
        int $authVersion,
        string $updatedAt,
    ): void;
}
