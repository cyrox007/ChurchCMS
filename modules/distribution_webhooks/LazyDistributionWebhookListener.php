<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\DistributionWebhooks;

use Closure;
use ChurchCMS\Core\Config;
use ChurchCMS\Core\DistributionEventListener;
use ChurchCMS\Modules\Publications\PublicationStore;

final class LazyDistributionWebhookListener implements DistributionEventListener
{
    private ?PublicationStore $publications = null;

    /** @param Closure(): PublicationStore $publicationStoreFactory */
    public function __construct(
        private readonly Closure $publicationStoreFactory,
    ) {
    }

    /** @param array<string,mixed> $payload */
    public function enqueue(string $eventType, array $payload): void
    {
        $publicId = trim((string) ($payload['public_id'] ?? ''));
        if ($publicId === '') {
            return;
        }

        $publication = $this->publicationStore()->findByPublicIdAnySite($publicId);
        if ($publication === null) {
            return;
        }

        $siteKey = $publication->siteKey;
        $eventPayload = [
            'public_id' => $publication->publicId,
            'site_key' => $siteKey,
            'type' => $publication->type->value,
            'status' => $publication->status->value,
            'slug' => $publication->slug,
            'title' => $publication->title,
            'excerpt' => $publication->excerpt,
            'published_at' => $publication->publishedAt?->format('Y-m-d H:i:s'),
            'updated_at' => $publication->updatedAt->format('Y-m-d H:i:s'),
            'organization_owner_id' => $publication->ownerOrganizationPublicId,
        ];

        $siteUrl = rtrim((string) Config::get('syndication.site_url', ''), '/');
        if ($siteUrl !== '') {
            $eventPayload['canonical_url'] = $siteUrl
                . '/publications/'
                . rawurlencode($publication->slug);
        }

        DistributionWebhookService::fromDatabase($siteKey)->enqueue(
            $eventType,
            $eventPayload,
        );
    }

    private function publicationStore(): PublicationStore
    {
        return $this->publications ??= ($this->publicationStoreFactory)();
    }
}
