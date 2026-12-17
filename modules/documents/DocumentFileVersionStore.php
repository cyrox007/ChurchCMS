<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

/** Предметные операции над версиями файлов документов. */
interface DocumentFileVersionStore
{
    /** @return list<DocumentFileVersion> */
    public function forDocument(int $documentId, int $limit = 100): array;

    public function nextVersionNumber(int $documentId): int;

    public function create(string $publicId, DocumentRecord $document, int $versionNumber, string $mediaPublicId, ?string $note): void;
}
