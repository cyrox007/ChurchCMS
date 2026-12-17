<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Предметное хранилище событий аудита.
 */
interface AuditLogStore
{
    public function record(
        string $eventType,
        string $severity,
        ?int $actorUserId,
        ?string $subjectType,
        ?string $subjectId,
        ?string $clientIp,
        ?string $userAgent,
        string $metadataJson,
        string $createdAt,
    ): void;
}
