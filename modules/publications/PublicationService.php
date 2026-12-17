<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Publications;

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\HtmlSanitizer;
use ChurchCMS\Core\PageCache;
use ChurchCMS\Core\Slugger;
use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Core\Uuid;
use ChurchCMS\Modules\Organizations\OrganizationRepository;
use DateTimeImmutable;
use InvalidArgumentException;

final class PublicationService
{
    public function __construct(
        private readonly PublicationStore $publications,
        private readonly PublicationTaxonomyStore $taxonomy,
        private readonly OrganizationRepository $organizations,
        private readonly StorageRuntime $storage,
    ) {
    }

    public static function fromDatabase(): self
    {
        $storage = DatabaseManager::getInstance();

        return new self(
            PublicationRepository::fromDatabase(),
            PublicationTaxonomyRepository::fromDatabase(),
            OrganizationRepository::fromDatabase(),
            $storage,
        );
    }

    /**
     * @param list<string> $syndicationTargets
     * @param list<string> $categoryNames
     * @param list<string> $tagNames
     */
    public function createDraft(
        string $title,
        string $slug = '',
        PublicationType $type = PublicationType::News,
        string $excerpt = '',
        string $bodyHtml = '',
        ?string $authorName = null,
        array $syndicationTargets = [],
        bool $commentsEnabled = false,
        string $siteKey = 'default',
        array $categoryNames = [],
        array $tagNames = [],
        ?string $ownerOrganizationPublicId = null,
    ): string {
        $data = $this->normalizeEditorData(
            title: $title,
            slug: $slug,
            type: $type,
            excerpt: $excerpt,
            bodyInput: $bodyHtml,
            authorName: $authorName,
            syndicationTargets: $syndicationTargets,
            commentsEnabled: $commentsEnabled,
            siteKey: $siteKey,
        );
        $categories = PublicationTaxonomyService::categoriesFromNames(
            $categoryNames,
        );
        $tags = PublicationTaxonomyService::tagsFromNames(
            $tagNames,
        );
        $ownerOrganizationPublicId = $this->organizationOwner(
            $ownerOrganizationPublicId,
            $data['site_key'],
        );

        $publicId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $this->storage->atomic(function () use (
            $publicId,
            $data,
            $ownerOrganizationPublicId,
            $categories,
            $tags,
            $now,
        ): void {
            $publicationId = $this->publications->create([
                'publicId' => $publicId,
                'siteKey' => $data['site_key'],
                'ownerOrganizationPublicId' => $ownerOrganizationPublicId,
                'type' => $data['type'],
                'status' => PublicationStatus::Draft->value,
                'slug' => $data['slug'],
                'title' => $data['title'],
                'excerpt' => $data['excerpt'],
                'bodyHtml' => $data['body_html'],
                'authorName' => $data['author_name'],
                'syndicationTargets' => $data['syndication_targets'],
                'commentsEnabled' => $data['comments_enabled'],
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);

            $this->taxonomy->replaceForPublication(
                $publicationId,
                $data['site_key'],
                $categories,
                $tags,
            );
        });

        return $publicId;
    }

    /**
     * @param list<string> $syndicationTargets
     * @param list<string> $categoryNames
     * @param list<string> $tagNames
     */
    public function update(
        string $publicId,
        string $title,
        string $slug,
        PublicationType $type,
        string $excerpt,
        string $bodyHtml,
        ?string $authorName,
        array $syndicationTargets,
        bool $commentsEnabled,
        string $siteKey = 'default',
        array $categoryNames = [],
        array $tagNames = [],
        ?string $ownerOrganizationPublicId = null,
    ): void {
        self::assertUuid($publicId);

        $data = $this->normalizeEditorData(
            title: $title,
            slug: $slug,
            type: $type,
            excerpt: $excerpt,
            bodyInput: $bodyHtml,
            authorName: $authorName,
            syndicationTargets: $syndicationTargets,
            commentsEnabled: $commentsEnabled,
            siteKey: $siteKey,
        );
        $categories = PublicationTaxonomyService::categoriesFromNames(
            $categoryNames,
        );
        $tags = PublicationTaxonomyService::tagsFromNames(
            $tagNames,
        );
        $ownerOrganizationPublicId =
            $ownerOrganizationPublicId !== null
                ? $this->organizationOwner(
                    $ownerOrganizationPublicId,
                    $data['site_key'],
                )
                : null;

        $updateData = [
            'type' => $data['type'],
            'slug' => $data['slug'],
            'title' => $data['title'],
            'excerpt' => $data['excerpt'],
            'bodyHtml' => $data['body_html'],
            'authorName' => $data['author_name'],
            'syndicationTargets' => $data['syndication_targets'],
            'commentsEnabled' => $data['comments_enabled'],
            'updatedAt' => gmdate('Y-m-d H:i:s'),
        ];
        if ($ownerOrganizationPublicId !== null) {
            $updateData['ownerOrganizationPublicId'] =
                $ownerOrganizationPublicId;
        }

        $this->storage->atomic(function () use (
            $publicId,
            $data,
            $updateData,
            $categories,
            $tags,
        ): void {
            $currentPublication =
                $this->publications->findForUpdateByPublicId(
                    $publicId,
                    $data['site_key'],
                );

            if ($currentPublication === null) {
                throw new InvalidArgumentException(
                    'Публикация не найдена.'
                );
            }

            PublicationRevisionService::fromDatabase()
                ->capture($currentPublication);

            $this->publications->update(
                $currentPublication,
                $updateData,
            );

            $this->taxonomy->replaceForPublication(
                $currentPublication->id,
                $data['site_key'],
                $categories,
                $tags,
            );
        });

        PageCache::bumpVersion();
    }

    public function schedule(
        string $publicId,
        DateTimeImmutable $when,
    ): void {
        self::assertUuid($publicId);

        $utc = $when->setTimezone(
            new \DateTimeZone('UTC'),
        );
        $now = new DateTimeImmutable(
            'now',
            new \DateTimeZone('UTC'),
        );

        if ($utc <= $now) {
            throw new InvalidArgumentException(
                'Время отложенной публикации должно быть в будущем.'
            );
        }

        $this->publications->schedule(
            $publicId,
            $utc->format('Y-m-d H:i:s'),
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    public function unschedule(string $publicId): void
    {
        self::assertUuid($publicId);

        $this->publications->unschedule(
            $publicId,
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    public function publish(
        string $publicId,
        ?DateTimeImmutable $when = null,
    ): void {
        self::assertUuid($publicId);
        $publishedAt = ($when ?? new DateTimeImmutable('now'))
            ->setTimezone(new \DateTimeZone('UTC'));

        $this->publications->publish(
            $publicId,
            $publishedAt->format('Y-m-d H:i:s'),
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    public function withdraw(
        string $publicId,
        string $siteKey = 'default',
    ): void {
        self::assertUuid($publicId);
        $siteKey = self::siteKey($siteKey);

        $publication = $this->publications->findByPublicId(
            $publicId,
            $siteKey,
        );
        $partnerVisible = $publication !== null
            && $publication->status === PublicationStatus::Published
            && $publication->publishedAt !== null
            && $publication->publishedAt <= new DateTimeImmutable('now')
            && in_array(
                'diocese',
                $publication->syndicationTargets,
                true,
            );

        $updatedAt = gmdate('Y-m-d H:i:s');
        $this->storage->atomic(function () use (
            $publicId,
            $siteKey,
            $updatedAt,
            $publication,
            $partnerVisible,
        ): void {
            $this->publications->withdraw(
                $publicId,
                $siteKey,
                $updatedAt,
                $partnerVisible ? $publication : null,
            );
        });

        PageCache::bumpVersion();
    }

    /** @param list<string> $targets */
    public function setSyndicationTargets(
        string $publicId,
        array $targets,
    ): void {
        self::assertUuid($publicId);
        $this->publications->setSyndicationTargets(
            $publicId,
            self::normalizeTargets($targets),
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    public function setCommentsEnabled(
        string $publicId,
        bool $enabled,
    ): void {
        self::assertUuid($publicId);
        $this->publications->setCommentsEnabled(
            $publicId,
            $enabled,
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    public function assignOrganizationOwner(
        string $publicId,
        string $organizationPublicId,
        string $siteKey = 'default',
    ): void {
        self::assertUuid($publicId);
        $siteKey = self::siteKey($siteKey);
        $organizationPublicId = $this->organizationOwner(
            $organizationPublicId,
            $siteKey,
        );

        if ($organizationPublicId === null) {
            throw new InvalidArgumentException(
                'Организация-владелец не найдена.'
            );
        }

        $this->publications->assignOrganizationOwner(
            $publicId,
            $siteKey,
            $organizationPublicId,
            gmdate('Y-m-d H:i:s'),
        );

        PageCache::bumpVersion();
    }

    private function normalizeEditorData(
        string $title,
        string $slug,
        PublicationType $type,
        string $excerpt,
        string $bodyInput,
        ?string $authorName,
        array $syndicationTargets,
        bool $commentsEnabled,
        string $siteKey,
    ): array {
        $title = trim($title);
        $siteKey = trim($siteKey);

        $titleLength = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
        if ($title === '' || $titleLength > 255) {
            throw new InvalidArgumentException('Publication title is required and must be <= 255 characters.');
        }

        $slug = trim($slug);
        if ($slug === '') {
            $slug = Slugger::fromText($title);
        } else {
            $slug = Slugger::fromText($slug);
        }

        if ($slug === '' || strlen($slug) > 180) {
            throw new InvalidArgumentException('Invalid publication URL.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $siteKey) !== 1) {
            throw new InvalidArgumentException('Invalid site key.');
        }

        return [
            'title' => $title,
            'slug' => $slug,
            'type' => $type->value,
            'excerpt' => trim($excerpt),
            'body_html' => HtmlSanitizer::fromEditorInput($bodyInput),
            'author_name' => $authorName !== null && trim($authorName) !== '' ? trim($authorName) : null,
            'syndication_targets' => self::normalizeTargets($syndicationTargets),
            'comments_enabled' => $commentsEnabled,
            'site_key' => $siteKey,
        ];
    }

    private static function normalizeTargets(array $targets): array
    {
        $allowed = [];
        foreach ($targets as $target) {
            if (!is_string($target) || preg_match('/^[a-z][a-z0-9_.-]{1,63}$/D', $target) !== 1) {
                throw new InvalidArgumentException('Invalid syndication target.');
            }
            $allowed[$target] = true;
        }

        $result = array_keys($allowed);
        sort($result, SORT_STRING);
        return $result;
    }

    private function organizationOwner(
        ?string $publicId,
        string $siteKey,
    ): ?string {
        $repository = $this->organizations;
        $publicId = $publicId !== null
            ? trim($publicId)
            : '';

        if ($publicId === '') {
            return $repository->siteRoot($siteKey)?->publicId;
        }

        self::assertUuid($publicId);
        $organization = $repository->findByPublicId(
            $publicId,
            $siteKey,
        );

        if ($organization === null) {
            throw new InvalidArgumentException(
                'Организация-владелец не найдена на этом сайте.'
            );
        }

        if ($organization->status !== 'active') {
            throw new InvalidArgumentException(
                'Архивная организация не может владеть публикацией.'
            );
        }

        return $organization->publicId;
    }

    private static function siteKey(string $siteKey): string
    {
        $siteKey = trim($siteKey);

        if (
            preg_match(
                '/^[a-z0-9][a-z0-9_.-]{0,63}$/D',
                $siteKey,
            ) !== 1
        ) {
            throw new InvalidArgumentException('Invalid site key.');
        }

        return $siteKey;
    }

    private static function assertUuid(string $value): void
    {
        if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $value) !== 1) {
            throw new InvalidArgumentException('Invalid public id.');
        }
    }
}
