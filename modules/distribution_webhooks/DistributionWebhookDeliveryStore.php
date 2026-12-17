<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\DistributionWebhooks;

/** Предметные операции над очередью и состояниями доставки webhook-событий. */
interface DistributionWebhookDeliveryStore
{
    /** @param array<string,mixed> $payload */
    public function enqueue(
        DistributionWebhookEndpoint $endpoint,
        string $eventType,
        array $payload,
    ): void;

    /** @return list<array<string,mixed>> */
    public function due(int $limit = 25): array;

    public function claim(
        int $id,
        int $expectedAttemptCount,
        int $leaseSeconds = 120,
    ): bool;

    public function delivered(int $id, int $attemptCount, int $responseStatus): void;

    public function retry(
        int $id,
        int $attemptCount,
        string $errorCode,
        ?int $responseStatus,
        int $delaySeconds,
    ): void;

    public function dead(
        int $id,
        int $attemptCount,
        string $errorCode,
        ?int $responseStatus,
    ): void;

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 100): array;
}
