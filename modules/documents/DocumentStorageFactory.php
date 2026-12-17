<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Modules\Organizations\FederationRemoteProjectionRepository;
use ChurchCMS\Modules\Organizations\FederationRepository;
use ChurchCMS\Modules\Organizations\OrganizationRepository;

/** Собирает предметные сценарии из действующих SQL-адаптеров модуля. */
final class DocumentStorageFactory
{
    public static function runtime(): StorageRuntime
    {
        return DatabaseManager::getInstance();
    }

    public static function documentService(): DocumentService
    {
        return new DocumentService(
            DocumentRepository::fromDatabase(),
            OrganizationRepository::fromDatabase(),
            DocumentCategoryRepository::fromDatabase(),
            DocumentPartnerTombstoneRepository::fromDatabase(),
            self::runtime(),
        );
    }

    public static function categoryService(): DocumentCategoryService
    {
        return new DocumentCategoryService(
            DocumentCategoryRepository::fromDatabase(),
            self::runtime(),
        );
    }

    public static function fileVersionService(): DocumentFileVersionService
    {
        return new DocumentFileVersionService(
            DocumentRepository::fromDatabase(),
            DocumentFileVersionRepository::fromDatabase(),
            self::runtime(),
        );
    }

    public static function federatedDocumentFeedService(): FederatedDocumentFeedService
    {
        return new FederatedDocumentFeedService(
            DocumentRepository::fromDatabase(),
            FederationRepository::fromDatabase(),
            FederationRemoteProjectionRepository::fromDatabase(),
        );
    }
}
