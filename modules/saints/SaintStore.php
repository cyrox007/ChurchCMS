<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Saints;

/** Предметный контракт; SQL, BSON и команды Redis остаются в адаптере. */
interface SaintStore
{
    /** @param list<string>|null $ownerPublicIds @return list<SaintRecord> */
    public function adminList(?array $ownerPublicIds = null, string $siteKey = 'default'): array;

    /** @return list<SaintRecord> */
    public function published(string $siteKey = 'default'): array;

    /**
     * Страница опубликованного каталога в пределах одного сайта.
     * Порядок: sort_order, display_name, id. next_offset = null в конце.
     * @return array{items:list<SaintRecord>,next_offset:?int}
     */
    public function publishedPage(string $siteKey = 'default', int $offset = 0, int $limit = 50): array;

    public function find(string $publicId, string $siteKey = 'default'): ?SaintRecord;
    public function create(array $data): string;
    public function update(string $publicId, array $data, string $siteKey = 'default', ?int $expectedVersion = null): void;
    public function setStatus(string $publicId, string $status, string $siteKey = 'default', ?int $expectedVersion = null, ?\DateTimeImmutable $changedAt = null): void;
}
