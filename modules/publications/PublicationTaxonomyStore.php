<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Publications;

/** Предметные операции с категориями и тегами публикаций. */
interface PublicationTaxonomyStore
{
    /**
     * @return array{
     *     categories:list<array{public_id:string,name:string,slug:string}>,
     *     tags:list<array{public_id:string,name:string,slug:string}>
     * }
     */
    public function forPublication(int $publicationId): array;

    /**
     * @param list<int> $publicationIds
     * @return array<int,array{
     *     categories:list<array{public_id:string,name:string,slug:string}>,
     *     tags:list<array{public_id:string,name:string,slug:string}>
     * }>
     */
    public function forPublications(array $publicationIds): array;

    /**
     * @param list<string> $categories
     * @param list<string> $tags
     */
    public function replaceForPublication(
        int $publicationId,
        string $siteKey,
        array $categories,
        array $tags,
    ): void;
}
