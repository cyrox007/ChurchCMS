<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Documents;

use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Core\Uuid;
use ChurchCMS\Modules\Organizations\OrganizationStore;
use ChurchCMS\Modules\Organizations\OrganizationUnit;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class DocumentService
{
    public function __construct(
        private readonly DocumentStore $documents,
        private readonly OrganizationStore $organizations,
        private readonly DocumentCategoryStore $categories,
        private readonly DocumentPartnerTombstoneStore $tombstones,
        private readonly StorageRuntime $storage,
    ) {
    }

    public static function fromDatabase(): self
    {
        return DocumentStorageFactory::documentService();
    }



    public function createDraft(
        string $title,
        ?string $ownerOrganizationPublicId = null,
        string $siteKey = 'default',
        string $documentType = 'document',
        ?string $documentNumber = null,
        ?string $issuedOn = null,
        string $summary = '',
        array $categoryNames = [],
    ): string {
        return $this->storage->atomic(fn(): string =>
            $this->createDraftWithinAtomic(
                $title,
                $ownerOrganizationPublicId,
                $siteKey,
                $documentType,
                $documentNumber,
                $issuedOn,
                $summary,
                $categoryNames,
            )
        );
    }

    /** Вызывается только внутри общей StorageRuntime::atomic-операции. */
    public function createDraftWithinAtomic(
        string $title,
        ?string $ownerOrganizationPublicId = null,
        string $siteKey = 'default',
        string $documentType = 'document',
        ?string $documentNumber = null,
        ?string $issuedOn = null,
        string $summary = '',
        array $categoryNames = [],
    ): string {
        $siteKey = self::siteKey($siteKey);
        $owner = $this->resolveOrganization($ownerOrganizationPublicId, $siteKey);
        $title = self::requiredText($title, 255, 'Название документа обязательно.');
        $documentType = self::machineKey($documentType, 'Некорректный тип документа.');
        $documentNumber = self::optionalText($documentNumber, 120, 'Номер документа слишком длинный.');
        $issuedOn = self::date($issuedOn);
        $summary = self::text($summary, 4000, 'Краткое описание документа слишком длинное.');

        $publicId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $this->documents->create([
            'publicId' => $publicId,
            'siteKey' => $siteKey,
            'ownerOrganizationPublicId' => $owner->publicId,
            'status' => 'draft',
            'visibility' => 'private',
            'title' => $title,
            'documentType' => $documentType,
            'documentNumber' => $documentNumber,
            'issuedOn' => $issuedOn,
            'summary' => $summary,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        $document = $this->documents->findByPublicId($publicId, $siteKey);
        if ($document === null) {
            throw new InvalidArgumentException('Созданный документ не найден.');
        }

        $this->categories->replaceForDocument(
            $document->id,
            $siteKey,
            DocumentCategoryService::fromNames($categoryNames),
        );

        return $publicId;
    }

    public function updateDetails(
        string $documentPublicId,
        string $title,
        string $documentType,
        ?string $documentNumber,
        ?string $issuedOn,
        string $summary,
        string $siteKey = 'default',
        array $categoryNames = [],
    ): void {
        $this->storage->atomic(fn() =>
            $this->updateDetailsWithinAtomic(
                $documentPublicId,
                $title,
                $documentType,
                $documentNumber,
                $issuedOn,
                $summary,
                $siteKey,
                $categoryNames,
            )
        );
    }

    /** Вызывается только внутри общей StorageRuntime::atomic-операции. */
    public function updateDetailsWithinAtomic(
        string $documentPublicId,
        string $title,
        string $documentType,
        ?string $documentNumber,
        ?string $issuedOn,
        string $summary,
        string $siteKey = 'default',
        array $categoryNames = [],
    ): void {
        $siteKey = self::siteKey($siteKey);
        $document = $this->documents->findByPublicId(trim($documentPublicId), $siteKey);

        if ($document === null || $document->status === 'archived') {
            throw new InvalidArgumentException('Документ недоступен для редактирования.');
        }

        $this->documents->updateDetails($document, [
            'title' => self::requiredText($title, 255, 'Название документа обязательно.'),
            'documentType' => self::machineKey($documentType, 'Некорректный тип документа.'),
            'documentNumber' => self::optionalText($documentNumber, 120, 'Номер документа слишком длинный.'),
            'issuedOn' => self::date($issuedOn),
            'summary' => self::text($summary, 4000, 'Краткое описание документа слишком длинное.'),
            'updatedAt' => gmdate('Y-m-d H:i:s'),
        ]);

        $this->categories->replaceForDocument(
            $document->id,
            $siteKey,
            DocumentCategoryService::fromNames($categoryNames),
        );
    }

    public function assignOrganizationOwner(
        string $documentPublicId,
        string $organizationPublicId,
        string $siteKey = 'default',
    ): void {
        $siteKey = self::siteKey($siteKey);
        $document = $this->documents->findByPublicId($documentPublicId, $siteKey);
        if ($document === null) {
            throw new InvalidArgumentException('Документ не найден.');
        }

        $organization = $this->resolveOrganization($organizationPublicId, $siteKey);
        $this->documents->assignOrganizationOwner(
            $document,
            $organization->publicId,
            gmdate('Y-m-d H:i:s'),
        );
    }



    public function publish(
        string $documentPublicId,
        string $siteKey = 'default',
    ): void {
        $siteKey = self::siteKey($siteKey);
        $document = $this->documents->findByPublicId(
            $documentPublicId,
            $siteKey,
        );

        if ($document === null || $document->status === 'archived') {
            throw new InvalidArgumentException(
                'Документ нельзя опубликовать.'
            );
        }

        $this->transitionExternalState(
            $document,
            'published',
            $document->visibility,
        );
    }

    public function withdraw(
        string $documentPublicId,
        string $siteKey = 'default',
    ): void {
        $siteKey = self::siteKey($siteKey);
        $document = $this->documents->findByPublicId(
            $documentPublicId,
            $siteKey,
        );

        if ($document === null || $document->status === 'archived') {
            throw new InvalidArgumentException(
                'Документ нельзя снять с публикации.'
            );
        }

        $this->transitionExternalState(
            $document,
            'draft',
            'private',
            'withdrawn',
        );
    }

    public function setVisibility(
        string $documentPublicId,
        string $visibility,
        string $siteKey = 'default',
    ): void {
        $siteKey = self::siteKey($siteKey);
        $visibility = self::visibility($visibility);
        $document = $this->documents->findByPublicId(
            $documentPublicId,
            $siteKey,
        );

        if ($document === null) {
            throw new InvalidArgumentException(
                'Документ не найден.'
            );
        }

        if ($visibility !== 'private' && $document->status !== 'published') {
            throw new InvalidArgumentException(
                'Публичная видимость доступна только опубликованному документу.'
            );
        }

        $this->transitionExternalState(
            $document,
            $document->status,
            $visibility,
            'visibility_changed',
        );
    }

    public function archive(
        string $documentPublicId,
        string $siteKey = 'default',
    ): void {
        $siteKey = self::siteKey($siteKey);
        $document = $this->documents->findByPublicId(
            $documentPublicId,
            $siteKey,
        );

        if ($document === null) {
            throw new InvalidArgumentException(
                'Документ не найден.'
            );
        }

        $this->transitionExternalState(
            $document,
            'archived',
            'private',
            'archived',
        );
    }

    private function transitionExternalState(
        DocumentRecord $document,
        string $status,
        string $visibility,
        ?string $leaveReason = null,
    ): void {
        $wasFederated = self::isFederated($document);
        $willBeFederated = $status === 'published' && $visibility === 'federated';

        $this->storage->atomic(function () use (
            $document,
            $status,
            $visibility,
            $leaveReason,
            $wasFederated,
            $willBeFederated,
        ): void {
            $updatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            if ($wasFederated && !$willBeFederated) {
                $this->tombstones->record($document, $leaveReason ?? 'withdrawn', $updatedAt);
            }
            if (!$wasFederated && $willBeFederated) {
                $this->tombstones->clear($document);
            }

            $this->documents->updateState(
                $document,
                $status,
                $visibility,
                $updatedAt->format('Y-m-d H:i:s'),
            );
        });
    }



    private static function isFederated(
        DocumentRecord $document,
    ): bool {
        return $document->status === 'published'
            && $document->visibility === 'federated';
    }

    private function resolveOrganization(
        ?string $publicId,
        string $siteKey,
    ): OrganizationUnit {
        $publicId = trim((string) ($publicId ?? ''));

        $organization = $publicId !== ''
            ? $this->organizations->findByPublicId(
                $publicId,
                $siteKey,
            )
            : $this->organizations->siteRoot($siteKey);

        if (
            $organization === null
            || $organization->status !== 'active'
        ) {
            throw new InvalidArgumentException(
                'Активная организация для документа не найдена.'
            );
        }

        return $organization;
    }

    private static function siteKey(string $value): string
    {
        $value = trim($value);

        if (
            preg_match(
                '/^[a-z0-9][a-z0-9_.-]{0,63}$/D',
                $value,
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Некорректный site key документов.'
            );
        }

        return $value;
    }

    private static function visibility(string $value): string
    {
        $value = trim($value);

        if (!in_array($value, ['private', 'public', 'federated'], true)) {
            throw new InvalidArgumentException(
                'Некорректная видимость документа.'
            );
        }

        return $value;
    }

    private static function machineKey(
        string $value,
        string $message,
    ): string {
        $value = trim($value);

        if (
            preg_match(
                '/^[a-z][a-z0-9_.:-]{1,63}$/D',
                $value,
            ) !== 1
        ) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private static function requiredText(
        string $value,
        int $limit,
        string $message,
    ): string {
        $value = trim($value);

        if ($value === '' || self::length($value) > $limit) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private static function optionalText(
        ?string $value,
        int $limit,
        string $message,
    ): ?string {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        if (self::length($value) > $limit) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private static function text(
        string $value,
        int $limit,
        string $message,
    ): string {
        $value = trim($value);

        if (self::length($value) > $limit) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private static function date(?string $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value,
        );
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date === false
            || (
                is_array($errors)
                && (
                    ($errors['warning_count'] ?? 0) > 0
                    || ($errors['error_count'] ?? 0) > 0
                )
            )
            || $date->format('Y-m-d') !== $value
        ) {
            throw new InvalidArgumentException(
                'Некорректная дата документа.'
            );
        }

        return $value;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : strlen($value);
    }
}
