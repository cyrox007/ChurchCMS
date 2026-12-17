<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\DistributionWebhooks;

/** Предметные операции над адресатами исходящих webhook-событий. */
interface DistributionWebhookEndpointStore
{
    /** @param list<string> $eventTypes */
    public function create(
        string $siteKey,
        string $name,
        string $endpointUrl,
        string $secret,
        array $eventTypes,
    ): string;

    /** @return list<DistributionWebhookEndpoint> */
    public function activeForEvent(string $siteKey, string $eventType): array;

    /** @return list<DistributionWebhookEndpoint> */
    public function all(string $siteKey): array;

    public function setActive(
        string $publicId,
        bool $active,
        string $siteKey = 'default',
    ): void;
}
