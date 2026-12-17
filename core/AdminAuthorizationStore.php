<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Предметные операции проверки административных разрешений и областей доступа.
 */
interface AdminAuthorizationStore
{
    public function hasPermission(int $userId, string $permission): bool;

    /**
     * null означает глобальное разрешение, пустой массив — отсутствие доступа.
     *
     * @return list<string>|null
     */
    public function permissionScopeKeys(
        int $userId,
        string $permission,
        string $siteKey,
        string $scopeType,
    ): ?array;

    /**
     * @return list<string>
     */
    public function roles(int $userId): array;
}
