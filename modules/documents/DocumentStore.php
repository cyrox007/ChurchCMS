<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

use DateTimeImmutable;

/** Предметные операции над документами без зависимости от SQL или PDO. */
interface DocumentStore
{
    public function findByPublicId(string $publicId, string $siteKey = 'default'): ?DocumentRecord;

    /**
     * null означает глобальный доступ без owner-фильтра.
     * @param list<string>|null $ownerPublicIds
     * @return list<DocumentRecord>
     */
    public function adminList(?array $ownerPublicIds, string $siteKey = 'default', int $limit = 200): array;

    /** @return list<DocumentRecord> */
    public function forOrganization(string $organizationPublicId, string $siteKey = 'default', int $limit = 100): array;

    /** @return list<DocumentRecord> */
    public function publishedPublic(string $siteKey = 'default', int $limit = 50): array;

    /** @return list<DocumentRecord> */
    public function forFederation(string $siteKey = 'default', int $limit = 100): array;

    /** @return list<DocumentRecord> */
    public function federatedUpdatedSince(DateTimeImmutable $updatedSince, string $siteKey = 'default', int $limit = 100, ?string $afterPublicId = null): array;

    /**
     * @param array{publicId:string,siteKey:string,ownerOrganizationPublicId:string,status:string,visibility:string,title:string,documentType:string,documentNumber:?string,issuedOn:?string,summary:string,createdAt:string,updatedAt:string} $data
     */
    public function create(array $data): void;

    /**
     * @param array{title:string,documentType:string,documentNumber:?string,issuedOn:?string,summary:string,updatedAt:string} $data
     */
    public function updateDetails(DocumentRecord $document, array $data): void;

    public function assignOrganizationOwner(DocumentRecord $document, string $organizationPublicId, string $updatedAt): void;

    public function updateState(DocumentRecord $document, string $status, string $visibility, string $updatedAt): void;

    /** Блокирует строку документа в рамках текущей атомарной операции. */
    public function lockForUpdate(int $documentId): void;
}
