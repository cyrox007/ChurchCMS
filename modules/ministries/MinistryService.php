<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Ministries;

use ChurchCMS\Core\HtmlSanitizer;
use ChurchCMS\Core\Uuid;
use ChurchCMS\Modules\Organizations\OrganizationAccessService;
use ChurchCMS\Modules\Organizations\OrganizationUnit;
use InvalidArgumentException;

final class MinistryService
{
    public function __construct(
        private readonly MinistryStore $repository,
        private readonly OrganizationAccessService $organizations,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public static function fromDatabase(): self
    {
        return new self(MinistryRepository::fromDatabase(), OrganizationAccessService::fromDatabase());
    }

    public function createDraft(
        string $ownerOrganizationPublicId,
        string $title,
        ?string $shortTitle,
        ?string $leaderName,
        ?string $contactEmail,
        ?string $contactPhone,
        string $summary,
        string $descriptionInput,
        int $sortOrder = 0,
        string $siteKey = 'default',
    ): string {
        $siteKey = self::siteKey($siteKey);
        $owner = $this->organization($ownerOrganizationPublicId, $siteKey);
        $now = $this->now();
        $data = $this->normalized(
            $owner->publicId,
            $title,
            $shortTitle,
            $leaderName,
            $contactEmail,
            $contactPhone,
            $summary,
            $descriptionInput,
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
        string $title,
        ?string $shortTitle,
        ?string $leaderName,
        ?string $contactEmail,
        ?string $contactPhone,
        string $summary,
        string $descriptionInput,
        int $sortOrder = 0,
        string $siteKey = 'default',
        ?int $expectedVersion = null,
    ): void {
        $siteKey = self::siteKey($siteKey);
        $current = $this->repository->find($publicId, $siteKey);
        if ($current === null) {
            throw new InvalidArgumentException('Служение не найдено.');
        }
        $owner = $this->organization($ownerOrganizationPublicId, $siteKey);

        $data = $this->normalized(
            $owner->publicId,
            $title,
            $shortTitle,
            $leaderName,
            $contactEmail,
            $contactPhone,
            $summary,
            $descriptionInput,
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
            throw new InvalidArgumentException('Служение не найдено.');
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
        string $title,
        ?string $shortTitle,
        ?string $leaderName,
        ?string $contactEmail,
        ?string $contactPhone,
        string $summary,
        string $descriptionInput,
        int $sortOrder,
    ): array {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Название служения должно содержать от 1 до 255 символов.');
        }
        $contactEmail = self::nullable($contactEmail, 255);
        if ($contactEmail !== null && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Некорректный email служения.');
        }

        return [
            'owner_organization_public_id' => $ownerOrganizationPublicId,
            'title' => $title,
            'short_title' => self::nullable($shortTitle, 160),
            'leader_name' => self::nullable($leaderName, 255),
            'contact_email' => $contactEmail,
            'contact_phone' => self::nullable($contactPhone, 64),
            'summary' => mb_substr(trim($summary), 0, 2000),
            'description_html' => HtmlSanitizer::fromEditorInput($descriptionInput),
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
