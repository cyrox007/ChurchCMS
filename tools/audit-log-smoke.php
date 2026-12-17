<?php

declare(strict_types=1);

use ChurchCMS\Core\AuditLog;
use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\Request;

require dirname(__DIR__) . '/core.php';

function failAuditLogSmoke(string $message): never
{
    fwrite(STDERR, "Ошибка проверки журнала действий: {$message}\n");
    exit(1);
}

$pdo = DatabaseManager::getInstance()->connection();
$eventType = 'audit.smoke.' . bin2hex(random_bytes(8));
$userAgent = 'AuditLog smoke ' . str_repeat('x', 300);
$request = new Request(server: [
    'REMOTE_ADDR' => '203.0.113.17',
    'HTTP_USER_AGENT' => $userAgent,
]);

AuditLog::setStore(null);
AuditLog::emit(
    $eventType,
    'warning',
    null,
    null,
    null,
    [
        'visible' => 'проверка',
        'password' => 'не сохранять',
        'nested' => [
            'api_token' => 'не сохранять',
            'visible' => true,
        ],
    ],
    $request,
);

$statement = $pdo->prepare(
    'SELECT
        event_type,
        severity,
        actor_user_id,
        subject_type,
        subject_id,
        client_ip,
        user_agent,
        metadata_json,
        created_at
     FROM audit_events
     WHERE event_type = :event_type
     ORDER BY id DESC
     LIMIT 1'
);
$statement->execute(['event_type' => $eventType]);
$row = $statement->fetch(PDO::FETCH_ASSOC);

if (!is_array($row)) {
    failAuditLogSmoke('Событие не появилось в таблице audit_events.');
}

$metadata = json_decode(
    (string) $row['metadata_json'],
    true,
    64,
    JSON_THROW_ON_ERROR,
);

if (
    $row['event_type'] !== $eventType
    || $row['severity'] !== 'warning'
    || $row['actor_user_id'] !== null
    || $row['subject_type'] !== null
    || $row['subject_id'] !== null
    || $row['client_ip'] !== '203.0.113.17'
    || $row['user_agent'] !== substr($userAgent, 0, 255)
    || !is_array($metadata)
    || ($metadata['visible'] ?? null) !== 'проверка'
    || isset($metadata['password'])
    || isset($metadata['nested']['api_token'])
    || ($metadata['nested']['visible'] ?? null) !== true
    || !is_string($row['created_at'])
    || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/D', $row['created_at']) !== 1
) {
    failAuditLogSmoke('Сохранённые поля события не соответствуют контракту.');
}

$pdo->prepare(
    'DELETE FROM audit_events WHERE event_type = :event_type'
)->execute(['event_type' => $eventType]);

echo "Проверка записи журнала действий в PostgreSQL пройдена.\n";
