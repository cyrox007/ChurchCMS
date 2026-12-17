<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

use DateTimeImmutable;

/** Предметные операции над отметками удаления документов для партнёров. */
interface DocumentPartnerTombstoneStore
{
    public function record(DocumentRecord $document, string $reason = 'withdrawn', ?DateTimeImmutable $withdrawnAt = null): void;

    public function clear(DocumentRecord $document): void;

    /**
     * @return list<array{id:int,document_public_id:string,organization_owner_public_id:string,reason:string,withdrawn_at:DateTimeImmutable,updated_at:DateTimeImmutable}>
     */
    public function updatedSince(DateTimeImmutable $updatedSince, string $siteKey = 'default', int $limit = 100, ?string $afterPublicId = null): array;
}
