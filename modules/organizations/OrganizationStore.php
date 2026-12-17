<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Organizations;

/** Предметные операции над организационной структурой без привязки к типу базы. */
interface OrganizationStore
{
    public function findByPublicId(
        string $publicId,
        string $siteKey = 'default',
    ): ?OrganizationUnit;

    public function findById(
        int $id,
        string $siteKey = 'default',
    ): ?OrganizationUnit;

    public function findByPath(
        string $path,
        string $siteKey = 'default',
    ): ?OrganizationUnit;

    public function siteRoot(
        string $siteKey = 'default',
    ): ?OrganizationUnit;

    /** @return list<OrganizationUnit> */
    public function subtree(OrganizationUnit $root): array;

    /** @return list<OrganizationUnit> */
    public function tree(string $siteKey = 'default'): array;

    /**
     * Создаёт организацию.
     *
     * @param array{
     *     publicId:string,
     *     siteKey:string,
     *     parentId:?int,
     *     type:string,
     *     status:string,
     *     slug:string,
     *     path:string,
     *     name:string,
     *     shortName:?string,
     *     legalName:?string,
     *     descriptionHtml:string,
     *     sortOrder:int,
     *     createdAt:string,
     *     updatedAt:string
     * } $data
     */
    public function create(array $data): string;

    /**
     * Обновляет данные узла структуры.
     *
     * @param array{
     *     parentId:?int,
     *     type:string,
     *     slug:string,
     *     path:string,
     *     name:string,
     *     shortName:?string,
     *     legalName:?string,
     *     descriptionHtml:string,
     *     sortOrder:int,
     *     updatedAt:string
     * } $data
     */
    public function update(OrganizationUnit $unit, array $data): void;

    /** @param array<int,string> $paths Идентификатор узла => новый путь. */
    public function updatePaths(array $paths, string $updatedAt): void;

    /** @param list<OrganizationUnit> $units */
    public function updateStatuses(array $units, string $status, string $updatedAt): void;

    public function registerSiteRoot(
        string $siteKey,
        int $organizationId,
        string $profile,
        string $createdAt,
    ): void;
}
