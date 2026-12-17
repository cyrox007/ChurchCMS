<?php

declare(strict_types=1);

namespace ChurchCMS\App\Services;

use ChurchCMS\Core\AdminAuthorizationRepository;
use ChurchCMS\Core\AdminAuthorizationStore;

final class AuthorizationService
{
    public function __construct(
        private readonly AdminAuthorizationStore $store,
    ) {
    }

    public static function fromDatabase(): self
    {
        return new self(AdminAuthorizationRepository::fromDatabase());
    }

    public function hasPermission(int $userId, string $permission): bool
    {
        if ($userId <= 0 || $permission === '') {
            return false;
        }

        return $this->store->hasPermission($userId, $permission);
    }

    /**
     * Возвращает scope keys для разрешения в конкретном измерении.
     *
     * null означает глобальное разрешение без scope-ограничений.
     * Пустой массив означает, что разрешения в указанном scope нет.
     *
     * Если у назначения роли нет ни одной scope-записи, оно глобальное.
     * Если хотя бы один scope у назначения есть, действуют только явно
     * совпавшие site/type scope-записи.
     *
     * @return list<string>|null
     */
    public function permissionScopeKeys(
        int $userId,
        string $permission,
        string $siteKey,
        string $scopeType,
    ): ?array {
        $permission = trim($permission);
        $siteKey = trim($siteKey);
        $scopeType = trim($scopeType);

        if (
            $userId <= 0
            || $permission === ''
            || $siteKey === ''
            || $scopeType === ''
        ) {
            return [];
        }

        return $this->store->permissionScopeKeys(
            $userId,
            $permission,
            $siteKey,
            $scopeType,
        );
    }

    /**
     * @return list<string>
     */
    public function roles(int $userId): array
    {
        return $this->store->roles($userId);
    }
}
