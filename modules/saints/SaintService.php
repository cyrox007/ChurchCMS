<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Saints;

use ChurchCMS\Core\HtmlSanitizer;
use ChurchCMS\Core\Uuid;
use ChurchCMS\Modules\Organizations\OrganizationAccessService;
use ChurchCMS\Modules\Organizations\OrganizationUnit;
use InvalidArgumentException;

final class SaintService
{
    public function __construct(
        private readonly SaintStore $repository,
        private readonly OrganizationAccessService $organizations,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public static function fromDatabase(): self
    {
        return new self(SaintRepository::fromDatabase(), OrganizationAccessService::fromDatabase());
    }

    public function createDraft(
        string $ownerOrganizationPublicId,
        string $displayName,
        ?string $saintRank,
        ?string $secularName,
        ?string $commemorationText,
        string $summary,
        string $biographyInput,
        int $sortOrder = 0,
        string $siteKey = 'default',
    ): string {
        $siteKey = self::siteKey($siteKey);
        $owner = $this->organization($ownerOrganizationPublicId, $siteKey);
        $now = $this->now();
        $data = $this->normalized(
            $owner->publicId,
            $displayName,
            $saintRank,
            $secularName,
            $commemorationText,
            $summary,
            $biographyInput,
            $sortOrder,
        );
        $data += [
            'public_id' => Uuid::v4(),
            'site_key' => $siteKey,
            'status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        return $this->repository->create($data);
    }

    public function update(
        string $publicId,
        string $ownerOrganizationPublicId,
        string $displayName,
        ?string $saintRank,
        ?string $secularName,
        ?string $commemorationText,
        string $summary,
        string $biographyInput,
        int $sortOrder = 0,
        string $siteKey = 'default',
        ?int $expectedVersion = null,
    ): void {
        $siteKey = self::siteKey($siteKey);
        $current = $this->repository->find($publicId, $siteKey);
        if ($current === null) {
            throw new InvalidArgumentException('Карточка святого не найдена.');
        }
        $owner = $this->organization($ownerOrganizationPublicId, $siteKey);
        $data = $this->normalized(
            $owner->publicId,
            $displayName,
            $saintRank,
            $secularName,
            $commemorationText,
            $summary,
            $biographyInput,
            $sortOrder,
        );
        $data['updated_at'] = $this->now();
        $this->repository->update($publicId, $data, $siteKey, $expectedVersion ?? $current->editVersion);
    }

    public function publish(string $publicId, string $siteKey = 'default', ?int $expectedVersion = null): void
    {
        $this->setStatus($publicId, 'published', self::siteKey($siteKey), $expectedVersion);
    }

    public function unpublish(string $publicId, string $siteKey = 'default', ?int $expectedVersion = null): void
    {
        $this->setStatus($publicId, 'draft', self::siteKey($siteKey), $expectedVersion);
    }

    private function setStatus(string $publicId, string $status, string $siteKey, ?int $expectedVersion): void
    {
        $current = $this->repository->find($publicId, $siteKey);
        if ($current === null) {
            throw new InvalidArgumentException('Карточка святого не найдена.');
        }
        $this->repository->setStatus($publicId, $status, $siteKey, $expectedVersion ?? $current->editVersion);
    }

    private function now(): string
    {
        $instant = $this->clock === null ? new \DateTimeImmutable('now') : ($this->clock)();
        if (!$instant instanceof \DateTimeImmutable) {
            throw new \LogicException('Часы должны возвращать DateTimeImmutable.');
        }
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function organization(string $publicId, string $siteKey): OrganizationUnit
    {
        $organization = $this->organizations->findUnit(trim($publicId), $siteKey);
        if ($organization === null || $organization->status !== 'active') {
            throw new InvalidArgumentException('Организация-владелец недоступна.');
        }
        return $organization;
    }

    private function normalized(
        string $ownerOrganizationPublicId,
        string $displayName,
        ?string $saintRank,
        ?string $secularName,
        ?string $commemorationText,
        string $summary,
        string $biographyInput,
        int $sortOrder,
    ): array {
        $displayName = trim($displayName);
        if ($displayName === '' || mb_strlen($displayName) > 255) {
            throw new InvalidArgumentException('Имя святого должно содержать от 1 до 255 символов.');
        }

        return [
            'owner_organization_public_id' => $ownerOrganizationPublicId,
            'saint_rank' => self::nullable($saintRank, 64),
            'display_name' => $displayName,
            'secular_name' => self::nullable($secularName, 255),
            'commemoration_text' => self::nullable($commemorationText, 500),
            'summary' => mb_substr(trim($summary), 0, 2000),
            'biography_html' => HtmlSanitizer::fromEditorInput($biographyInput),
            'sort_order' => max(-100000, min(100000, $sortOrder)),
        ];
    }

    private static function siteKey(string $siteKey): string
    {
        $siteKey = trim($siteKey);
        if ($siteKey === '' || strlen($siteKey) > 64) {
            throw new InvalidArgumentException('Некорректный site_key.');
        }
        return $siteKey;
    }

    private static function nullable(?string $value, int $max): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
