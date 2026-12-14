<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Ministries;

/** Предметный контракт; SQL, BSON и команды Redis остаются в адаптере. */
interface MinistryStore
{
    /** @param list<string>|null $ownerPublicIds @return list<MinistryRecord> */
    public function adminList(?array $ownerPublicIds = null, string $siteKey = 'default'): array;

    /** @return list<MinistryRecord> */
    public function published(string $siteKey = 'default'): array;

    /**
     * Страница опубликованного каталога в пределах одного сайта.
     * Порядок: sort_order, title, id. next_offset = null в конце.
     * @return array{items:list<MinistryRecord>,next_offset:?int}
     */
    public function publishedPage(string $siteKey = 'default', int $offset = 0, int $limit = 50): array;

    public function find(string $publicId, string $siteKey = 'default'): ?MinistryRecord;
    public function create(array $data): string;
    public function update(string $publicId, array $data, string $siteKey = 'default', ?int $expectedVersion = null): void;
    public function setStatus(string $publicId, string $status, string $siteKey = 'default', ?int $expectedVersion = null, ?\DateTimeImmutable $changedAt = null): void;
}
