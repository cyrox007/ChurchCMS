<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Modules\Organizations\FederationRemoteProjectionRepository;
use ChurchCMS\Modules\Organizations\FederationRepository;
use ChurchCMS\Modules\Organizations\OrganizationRepository;
use PDO;

/** Собирает предметные сценарии из действующих SQL-адаптеров модуля. */
final class DocumentStorageFactory
{
    public static function runtime(): StorageRuntime
    {
        return DatabaseManager::getInstance();
    }

    public static function documentService(): DocumentService
    {
        $pdo = self::connection();

        return new DocumentService(
            new DocumentRepository($pdo),
            new OrganizationRepository($pdo),
            new DocumentCategoryRepository($pdo),
            new DocumentPartnerTombstoneRepository($pdo),
            self::runtime(),
        );
    }

    public static function categoryService(): DocumentCategoryService
    {
        return new DocumentCategoryService(
            new DocumentCategoryRepository(self::connection()),
            self::runtime(),
        );
    }

    public static function fileVersionService(): DocumentFileVersionService
    {
        $pdo = self::connection();

        return new DocumentFileVersionService(
            new DocumentRepository($pdo),
            new DocumentFileVersionRepository($pdo),
            self::runtime(),
        );
    }

    public static function federatedDocumentFeedService(): FederatedDocumentFeedService
    {
        $pdo = self::connection();

        return new FederatedDocumentFeedService(
            new DocumentRepository($pdo),
            new FederationRepository($pdo),
            new FederationRemoteProjectionRepository($pdo),
        );
    }

    private static function connection(): PDO
    {
        return DatabaseManager::getInstance()->connection();
    }
}
