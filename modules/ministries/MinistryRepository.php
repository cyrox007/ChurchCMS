<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Ministries;

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\ConcurrentModification;
use ChurchCMS\Core\Clock;
use PDO;

final class MinistryRepository implements MinistryStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromDatabase(): self
    {
        return new self(DatabaseManager::getInstance()->connection());
    }

    /** @return list<MinistryRecord> */
    public function adminList(?array $ownerPublicIds = null, string $siteKey = 'default'): array
    {
        $sql = 'SELECT * FROM ministries WHERE site_key = :site_key';
        $params = ['site_key' => $siteKey];

        if ($ownerPublicIds !== null) {
            if ($ownerPublicIds === []) {
                return [];
            }
            $placeholders = [];
            foreach (array_values($ownerPublicIds) as $index => $ownerPublicId) {
                $key = 'owner_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $ownerPublicId;
            }
            $sql .= ' AND owner_organization_public_id IN (' . implode(', ', $placeholders) . ')';
        }

        $sql .= ' ORDER BY sort_order ASC, title ASC, id ASC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    /** @return list<MinistryRecord> */
    public function published(string $siteKey = 'default'): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM ministries
             WHERE site_key = :site_key AND status = :status
             ORDER BY sort_order ASC, title ASC, id ASC'
        );
        $statement->execute(['site_key' => $siteKey, 'status' => 'published']);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    public function publishedPage(string $siteKey = 'default', int $offset = 0, int $limit = 50): array
    {
        if ($offset < 0 || $offset > PHP_INT_MAX - 200 || $limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Некорректные границы страницы каталога.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM ministries WHERE site_key = :site_key AND status = :status
             ORDER BY sort_order ASC, title ASC, id ASC LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':site_key', $siteKey);
        $statement->bindValue(':status', 'published');
        $statement->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        $hasMore = count($rows) > $limit;
        return [
            'items' => array_map(self::hydrate(...), array_slice($rows, 0, $limit)),
            'next_offset' => $hasMore ? $offset + $limit : null,
        ];
    }

    public function find(string $publicId, string $siteKey = 'default'): ?MinistryRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM ministries
             WHERE site_key = :site_key AND public_id = :public_id
             LIMIT 1'
        );
        $statement->execute(['site_key' => $siteKey, 'public_id' => $publicId]);
        $row = $statement->fetch();

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function create(array $data): string
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ministries (
                public_id, site_key, owner_organization_public_id, status,
                title, short_title, leader_name, contact_email, contact_phone,
                summary, description_html, sort_order, created_at, updated_at
             ) VALUES (
                :public_id, :site_key, :owner_organization_public_id, :status,
                :title, :short_title, :leader_name, :contact_email, :contact_phone,
                :summary, :description_html, :sort_order, :created_at, :updated_at
             )'
        );
        $statement->execute($data);

        return (string) $data['public_id'];
    }

    public function update(string $publicId, array $data, string $siteKey = 'default', ?int $expectedVersion = null): void
    {
        $data['expected_version'] = $this->versionForWrite($publicId, $siteKey, $expectedVersion);
        $data['public_id'] = $publicId;
        $data['site_key'] = $siteKey;
        $statement = $this->pdo->prepare(
            'UPDATE ministries SET
                owner_organization_public_id = :owner_organization_public_id,
                title = :title,
                short_title = :short_title,
                leader_name = :leader_name,
                contact_email = :contact_email,
                contact_phone = :contact_phone,
                summary = :summary,
                description_html = :description_html,
                sort_order = :sort_order,
                updated_at = :updated_at,
                edit_version = edit_version + 1
             WHERE site_key = :site_key AND public_id = :public_id AND edit_version = :expected_version'
        );
        $statement->execute($data);
        if ($statement->rowCount() !== 1) {
            throw new ConcurrentModification();
        }
    }

    public function setStatus(string $publicId, string $status, string $siteKey = 'default', ?int $expectedVersion = null, ?\DateTimeImmutable $changedAt = null): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ministries SET status = :status, updated_at = :updated_at, edit_version = edit_version + 1
             WHERE site_key = :site_key AND public_id = :public_id AND edit_version = :expected_version'
        );
        $statement->execute([
            'status' => $status,
            'expected_version' => $this->versionForWrite($publicId, $siteKey, $expectedVersion),
            'updated_at' => ($changedAt ?? (new Clock())->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'site_key' => $siteKey,
            'public_id' => $publicId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new ConcurrentModification();
        }
    }

    private function versionForWrite(string $publicId, string $siteKey, ?int $expected): int
    {
        $version = $expected ?? $this->find($publicId, $siteKey)?->editVersion;
        if ($version === null || $version < 1) {
            throw new ConcurrentModification();
        }
        return $version;
    }

    private static function hydrate(array $row): MinistryRecord
    {
        return new MinistryRecord(
            id: (int) $row['id'],
            publicId: (string) $row['public_id'],
            siteKey: (string) $row['site_key'],
            ownerOrganizationPublicId: (string) $row['owner_organization_public_id'],
            status: (string) $row['status'],
            title: (string) $row['title'],
            shortTitle: self::nullable($row['short_title'] ?? null),
            leaderName: self::nullable($row['leader_name'] ?? null),
            contactEmail: self::nullable($row['contact_email'] ?? null),
            contactPhone: self::nullable($row['contact_phone'] ?? null),
            summary: (string) ($row['summary'] ?? ''),
            descriptionHtml: (string) ($row['description_html'] ?? ''),
            sortOrder: (int) ($row['sort_order'] ?? 0),
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
            editVersion: (int) $row['edit_version'],
        );
    }

    private static function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }
}
