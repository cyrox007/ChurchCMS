<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

/** Предметные операции над рубриками документов. */
interface DocumentCategoryStore
{
    /** @return list<array{public_id:string,name:string,slug:string}> */
    public function forDocument(int $documentId): array;

    /** @param list<int> $documentIds
     *  @return array<int,list<array{public_id:string,name:string,slug:string}>>
     */
    public function forDocuments(array $documentIds): array;

    /** @return list<array{public_id:string,name:string,slug:string}> */
    public function allForSite(string $siteKey = 'default', int $limit = 500): array;

    /** @param list<string> $names */
    public function replaceForDocument(int $documentId, string $siteKey, array $names): void;
}
