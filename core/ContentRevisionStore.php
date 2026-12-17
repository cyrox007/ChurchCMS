<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

interface ContentRevisionStore
{
    /**
     * @param array<string,mixed> $snapshot
     */
    public function append(
        string $entityType,
        string $entityPublicId,
        array $snapshot,
        string $siteKey = 'default',
    ): ContentRevision;

    /**
     * @return list<ContentRevision>
     */
    public function forEntity(
        string $entityType,
        string $entityPublicId,
        string $siteKey = 'default',
        int $limit = 50,
    ): array;

    public function findByPublicId(
        string $publicId,
        string $siteKey = 'default',
    ): ?ContentRevision;
}
