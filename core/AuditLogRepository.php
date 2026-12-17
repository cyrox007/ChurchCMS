<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use PDO;

/**
 * SQL-адаптер журнала действий.
 */
final class AuditLogRepository implements AuditLogStore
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
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO audit_events (
                event_type,
                severity,
                actor_user_id,
                subject_type,
                subject_id,
                client_ip,
                user_agent,
                metadata_json,
                created_at
             ) VALUES (
                :event_type,
                :severity,
                :actor_user_id,
                :subject_type,
                :subject_id,
                :client_ip,
                :user_agent,
                :metadata_json,
                :created_at
             )'
        );

        $statement->execute([
            'event_type' => $eventType,
            'severity' => $severity,
            'actor_user_id' => $actorUserId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'client_ip' => $clientIp,
            'user_agent' => $userAgent,
            'metadata_json' => $metadataJson,
            'created_at' => $createdAt,
        ]);
    }
}
