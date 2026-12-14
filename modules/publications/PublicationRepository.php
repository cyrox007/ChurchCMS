<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Publications;

use ChurchCMS\Core\DatabaseManager;
use DateTimeImmutable;
use PDO;
use RuntimeException;

final class PublicationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromDatabase(): self
    {
        return new self(DatabaseManager::getInstance()->connection());
    }

    /**
     * @return list<Publication>
     */
    public function adminList(
        string $siteKey = 'default',
        int $limit = 100,
        ?array $ownerPublicIds = null,
    ): array {
        $limit = max(1, min(200, $limit));
        [$ownerSql, $ownerParameters] = self::ownerFilter(
            $ownerPublicIds,
        );

        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE site_key = :site_key
             ' . $ownerSql . '
             ORDER BY updated_at DESC, id DESC
             LIMIT :limit'
        );
        $statement->bindValue(':site_key', $siteKey);
        foreach ($ownerParameters as $parameter => $value) {
            $statement->bindValue($parameter, $value);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            fn(array $row): Publication => $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    /**
     * @return list<Publication>
     */
    public function adminSearch(
        string $query,
        string $siteKey = 'default',
        int $limit = 8,
        ?array $ownerPublicIds = null,
    ): array {
        $query = trim($query);
        $limit = max(1, min(20, $limit));

        if ($query === '') {
            return [];
        }

        $escaped = str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $query,
        );
        $pattern = '%' . $escaped . '%';
        [$ownerSql, $ownerParameters] = self::ownerFilter(
            $ownerPublicIds,
        );

        $statement = $this->pdo->prepare(
            "SELECT * FROM publications
             WHERE site_key = :site_key
               {$ownerSql}
               AND (
                    LOWER(title) LIKE LOWER(:title_pattern) ESCAPE '!'
                    OR LOWER(slug) LIKE LOWER(:slug_pattern) ESCAPE '!'
                    OR LOWER(excerpt) LIKE LOWER(:excerpt_pattern) ESCAPE '!'
               )
             ORDER BY updated_at DESC, id DESC
             LIMIT :limit"
        );
        $statement->bindValue(':site_key', $siteKey);
        foreach ($ownerParameters as $parameter => $value) {
            $statement->bindValue($parameter, $value);
        }
        $statement->bindValue(':title_pattern', $pattern);
        $statement->bindValue(':slug_pattern', $pattern);
        $statement->bindValue(':excerpt_pattern', $pattern);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            fn(array $row): Publication => $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    public function findByPublicId(string $publicId, string $siteKey = 'default', bool $forUpdate = false): ?Publication
    {
        if ($forUpdate && !$this->pdo->inTransaction()) {
            throw new \LogicException('Блокировка публикации требует активной транзакции.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE site_key = :site_key
               AND public_id = :public_id
             LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([
            'site_key' => $siteKey,
            'public_id' => $publicId,
        ]);

        $row = $statement->fetch();
        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findById(int $id): ?Publication
    {
        if ($id <= 0) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE id = :id
             LIMIT 1'
        );
        $statement->execute([
            'id' => $id,
        ]);

        $row = $statement->fetch();

        return is_array($row)
            ? $this->hydrate($row)
            : null;
    }

    /**
     * @return list<Publication>
     */
    public function published(
        string $siteKey = 'default',
        int $limit = 20,
        int $offset = 0,
    ): array {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);

        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE site_key = :site_key
               AND status = :status
               AND published_at IS NOT NULL
               AND published_at <= :now
             ORDER BY published_at DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':site_key', $siteKey);
        $statement->bindValue(':status', PublicationStatus::Published->value);
        $statement->bindValue(':now', gmdate('Y-m-d H:i:s'));
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            fn(array $row): Publication => $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    public function findPublishedBySlug(string $slug, string $siteKey = 'default'): ?Publication
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE site_key = :site_key
               AND slug = :slug
               AND status = :status
               AND published_at IS NOT NULL
               AND published_at <= :now
             LIMIT 1'
        );
        $statement->execute([
            'site_key' => $siteKey,
            'slug' => $slug,
            'status' => PublicationStatus::Published->value,
            'now' => gmdate('Y-m-d H:i:s'),
        ]);

        $row = $statement->fetch();
        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @return list<Publication>
     */
    public function publishedUpdatedSince(
        DateTimeImmutable $updatedSince,
        string $siteKey = 'default',
        int $limit = 100,
        ?string $afterPublicId = null,
    ): array {
        $limit = max(1, min(100, $limit));
        $timestamp = $updatedSince
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');

        if (
            $afterPublicId !== null
            && preg_match(
                '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di',
                $afterPublicId,
            ) !== 1
        ) {
            throw new \InvalidArgumentException(
                'Некорректный public ID курсора публикаций.'
            );
        }

        $cursorSql = $afterPublicId === null
            ? 'updated_at > :updated_since'
            : '(updated_at > :updated_since
                OR (
                    updated_at = :same_updated_at
                    AND public_id > :after_public_id
                ))';

        $statement = $this->pdo->prepare(
            'SELECT * FROM publications
             WHERE site_key = :site_key
               AND status = :status
               AND published_at IS NOT NULL
               AND published_at <= :now
               AND ' . $cursorSql . '
             ORDER BY updated_at ASC, public_id ASC
             LIMIT :limit'
        );
        $statement->bindValue(':site_key', $siteKey);
        $statement->bindValue(
            ':status',
            PublicationStatus::Published->value,
        );
        $statement->bindValue(':now', gmdate('Y-m-d H:i:s'));
        $statement->bindValue(':updated_since', $timestamp);
        if ($afterPublicId !== null) {
            $statement->bindValue(
                ':same_updated_at',
                $timestamp,
            );
            $statement->bindValue(
                ':after_public_id',
                $afterPublicId,
            );
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            fn(array $row): Publication => $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    /**
     * Атомарно переводит наступившие scheduled-публикации в published.
     *
     * @return list<string> public ID опубликованных материалов
     */
    public function publishDueScheduled(
        string $siteKey = 'default',
        int $limit = 50,
        ?DateTimeImmutable $now = null,
    ): array {
        $limit = max(1, min(200, $limit));
        $now ??= new DateTimeImmutable('now');
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $timestamp = $utc->format('Y-m-d H:i:s');

        $select = $this->pdo->prepare(
            'SELECT id, public_id
             FROM publications
             WHERE site_key = :site_key
               AND status = :scheduled
               AND published_at IS NOT NULL
               AND published_at <= :now
             ORDER BY published_at ASC, id ASC
             LIMIT :limit'
        );
        $select->bindValue(':site_key', $siteKey);
        $select->bindValue(
            ':scheduled',
            PublicationStatus::Scheduled->value,
        );
        $select->bindValue(':now', $timestamp);
        $select->bindValue(':limit', $limit, PDO::PARAM_INT);
        $select->execute();

        $publish = $this->pdo->prepare(
            'UPDATE publications
             SET status = :published,
                 updated_at = :updated_at
             WHERE id = :id
               AND status = :scheduled
               AND published_at IS NOT NULL
               AND published_at <= :now'
        );

        $published = [];

        foreach ($select->fetchAll() as $row) {
            $publish->execute([
                'published' => PublicationStatus::Published->value,
                'updated_at' => $timestamp,
                'id' => (int) $row['id'],
                'scheduled' => PublicationStatus::Scheduled->value,
                'now' => $timestamp,
            ]);

            if ($publish->rowCount() === 1) {
                $published[] = (string) $row['public_id'];
            }
        }

        return $published;
    }

    public function countEditorialWork(
        string $siteKey = 'default',
        ?array $ownerPublicIds = null,
    ): int {
        [$ownerSql, $ownerParameters] = self::ownerFilter(
            $ownerPublicIds,
        );
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM publications
             WHERE site_key = :site_key
               ' . $ownerSql . '
               AND status IN (:draft, :review)'
        );
        $parameters = [
            'site_key' => $siteKey,
            'draft' => PublicationStatus::Draft->value,
            'review' => PublicationStatus::Review->value,
        ];
        foreach ($ownerParameters as $parameter => $value) {
            $parameters[ltrim($parameter, ':')] = $value;
        }
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }

    public function countPublished(string $siteKey = 'default'): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM publications
             WHERE site_key = :site_key
               AND status = :status
               AND published_at IS NOT NULL
               AND published_at <= :now'
        );
        $statement->execute([
            'site_key' => $siteKey,
            'status' => PublicationStatus::Published->value,
            'now' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<Publication>
     */
    public function syndicated(string $target, string $siteKey = 'default', int $limit = 100): array
    {
        $items = $this->published($siteKey, min(100, max(1, $limit)), 0);

        return array_values(array_filter(
            $items,
            static fn(Publication $publication): bool =>
                in_array($target, $publication->syndicationTargets, true),
        ));
    }

    /**
     * @param list<string>|null $ownerPublicIds
     * @return array{0:string,1:array<string,string>}
     */
    private static function ownerFilter(?array $ownerPublicIds): array
    {
        if ($ownerPublicIds === null) {
            return ['', []];
        }

        $ownerPublicIds = array_values(array_unique(array_filter(
            $ownerPublicIds,
            static fn(mixed $value): bool =>
                is_string($value) && trim($value) !== '',
        )));

        if ($ownerPublicIds === []) {
            return ['AND 1 = 0', []];
        }

        $parameters = [];
        $placeholders = [];

        foreach ($ownerPublicIds as $index => $publicId) {
            $parameter = ':owner_' . $index;
            $placeholders[] = $parameter;
            $parameters[$parameter] = $publicId;
        }

        return [
            'AND owner_organization_public_id IN ('
                . implode(', ', $placeholders)
                . ')',
            $parameters,
        ];
    }

    private function hydrate(array $row): Publication
    {
        $targets = json_decode((string) ($row['syndication_targets'] ?? '[]'), true);
        if (!is_array($targets)) {
            $targets = [];
        }

        $type = PublicationType::tryFrom((string) ($row['type'] ?? ''));
        $status = PublicationStatus::tryFrom((string) ($row['status'] ?? ''));

        if ($type === null || $status === null) {
            throw new RuntimeException('Invalid publication row enum value.');
        }

        return new Publication(
            id: (int) $row['id'],
            publicId: (string) $row['public_id'],
            siteKey: (string) $row['site_key'],
            ownerOrganizationPublicId:
                isset($row['owner_organization_public_id'])
                && $row['owner_organization_public_id'] !== ''
                    ? (string) $row['owner_organization_public_id']
                    : null,
            type: $type,
            status: $status,
            slug: (string) $row['slug'],
            title: (string) $row['title'],
            excerpt: (string) ($row['excerpt'] ?? ''),
            bodyHtml: (string) ($row['body_html'] ?? ''),
            authorName: isset($row['author_name']) ? (string) $row['author_name'] : null,
            publishedAt: !empty($row['published_at']) ? new DateTimeImmutable((string) $row['published_at']) : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            updatedAt: new DateTimeImmutable((string) $row['updated_at']),
            syndicationTargets: array_values(array_filter($targets, 'is_string')),
            syndicationTitle: isset($row['syndication_title']) && $row['syndication_title'] !== '' ? (string) $row['syndication_title'] : null,
            syndicationExcerpt: isset($row['syndication_excerpt']) && $row['syndication_excerpt'] !== '' ? (string) $row['syndication_excerpt'] : null,
            commentsEnabled: self::dbBool($row['comments_enabled'] ?? false),
        );
    }

    private static function dbBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        return in_array(strtolower((string) $value), ['1', 't', 'true', 'yes', 'on'], true);
    }
}
