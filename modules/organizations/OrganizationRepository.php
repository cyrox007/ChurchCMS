<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Organizations;

use ChurchCMS\Core\DatabaseManager;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class OrganizationRepository implements OrganizationStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromDatabase(): self
    {
        return new self(
            DatabaseManager::getInstance()->connection(),
        );
    }

    public function findByPublicId(
        string $publicId,
        string $siteKey = 'default',
    ): ?OrganizationUnit {
        $statement = $this->pdo->prepare(
            'SELECT * FROM organization_units
             WHERE public_id = :public_id
               AND site_key = :site_key
             LIMIT 1'
        );
        $statement->execute([
            'public_id' => $publicId,
            'site_key' => $siteKey,
        ]);

        $row = $statement->fetch();

        return is_array($row)
            ? $this->hydrate($row)
            : null;
    }

    public function findById(
        int $id,
        string $siteKey = 'default',
    ): ?OrganizationUnit {
        if ($id <= 0) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT * FROM organization_units
             WHERE id = :id
               AND site_key = :site_key
             LIMIT 1'
        );
        $statement->execute([
            'id' => $id,
            'site_key' => $siteKey,
        ]);

        $row = $statement->fetch();

        return is_array($row)
            ? $this->hydrate($row)
            : null;
    }

    public function findByPath(
        string $path,
        string $siteKey = 'default',
    ): ?OrganizationUnit {
        $statement = $this->pdo->prepare(
            'SELECT * FROM organization_units
             WHERE path = :path
               AND site_key = :site_key
             LIMIT 1'
        );
        $statement->execute([
            'path' => $path,
            'site_key' => $siteKey,
        ]);

        $row = $statement->fetch();

        return is_array($row)
            ? $this->hydrate($row)
            : null;
    }

    public function siteRoot(
        string $siteKey = 'default',
    ): ?OrganizationUnit {
        $statement = $this->pdo->prepare(
            'SELECT u.*
             FROM organization_site_roots r
             INNER JOIN organization_units u
                ON u.id = r.organization_id
             WHERE r.site_key = :site_key
             LIMIT 1'
        );
        $statement->execute([
            'site_key' => $siteKey,
        ]);

        $row = $statement->fetch();

        return is_array($row)
            ? $this->hydrate($row)
            : null;
    }

    /**
     * @return list<OrganizationUnit>
     */
    public function subtree(
        OrganizationUnit $root,
    ): array {
        $statement = $this->pdo->prepare(
            'SELECT * FROM organization_units
             WHERE site_key = :site_key
               AND (
                    id = :id
                    OR path LIKE :path_prefix
               )
             ORDER BY path ASC, sort_order ASC, id ASC'
        );
        $statement->execute([
            'site_key' => $root->siteKey,
            'id' => $root->id,
            'path_prefix' => $root->path . '/%',
        ]);

        return array_map(
            fn(array $row): OrganizationUnit =>
                $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    /**
     * @return list<OrganizationUnit>
     */
    public function tree(
        string $siteKey = 'default',
    ): array {
        $statement = $this->pdo->prepare(
            'SELECT * FROM organization_units
             WHERE site_key = :site_key
             ORDER BY path ASC, sort_order ASC, id ASC'
        );
        $statement->execute([
            'site_key' => $siteKey,
        ]);

        return array_map(
            fn(array $row): OrganizationUnit =>
                $this->hydrate($row),
            $statement->fetchAll(),
        );
    }

    public function registerSiteRoot(string $siteKey, int $organizationId, string $profile, string $createdAt): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO organization_site_roots (
                site_key, organization_id, profile, created_at, updated_at
             ) VALUES (
                :site_key, :organization_id, :profile, :created_at, :updated_at
             )'
        );
        $statement->execute([
            'site_key' => $siteKey,
            'organization_id' => $organizationId,
            'profile' => $profile,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /** @param array<string,mixed> $data */
    public function create(array $data): string
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO organization_units (
                public_id, site_key, parent_id, unit_type, status, slug, path,
                name, short_name, legal_name, description_html, sort_order,
                created_at, updated_at
             ) VALUES (
                :public_id, :site_key, :parent_id, :unit_type, :status, :slug, :path,
                :name, :short_name, :legal_name, :description_html, :sort_order,
                :created_at, :updated_at
             )'
        );

        try {
            $statement->execute([
                'public_id' => $data['publicId'],
                'site_key' => $data['siteKey'],
                'parent_id' => $data['parentId'],
                'unit_type' => $data['type'],
                'status' => $data['status'],
                'slug' => $data['slug'],
                'path' => $data['path'],
                'name' => $data['name'],
                'short_name' => $data['shortName'],
                'legal_name' => $data['legalName'],
                'description_html' => $data['descriptionHtml'],
                'sort_order' => $data['sortOrder'],
                'created_at' => $data['createdAt'],
                'updated_at' => $data['updatedAt'],
            ]);
        } catch (PDOException $error) {
            if (self::isUniqueViolation($error)) {
                throw new InvalidArgumentException('Организация с таким адресом уже существует.', 0, $error);
            }
            throw $error;
        }

        return (string) $data['publicId'];
    }

    /** @param array<string,mixed> $data */
    public function update(OrganizationUnit $unit, array $data): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE organization_units
             SET parent_id = :parent_id, unit_type = :unit_type, slug = :slug,
                 path = :path, name = :name, short_name = :short_name,
                 legal_name = :legal_name, description_html = :description_html,
                 sort_order = :sort_order, updated_at = :updated_at
             WHERE id = :id'
        );

        try {
            $statement->execute([
                'parent_id' => $data['parentId'],
                'unit_type' => $data['type'],
                'slug' => $data['slug'],
                'path' => $data['path'],
                'name' => $data['name'],
                'short_name' => $data['shortName'],
                'legal_name' => $data['legalName'],
                'description_html' => $data['descriptionHtml'],
                'sort_order' => $data['sortOrder'],
                'updated_at' => $data['updatedAt'],
                'id' => $unit->id,
            ]);
        } catch (PDOException $error) {
            if (self::isUniqueViolation($error)) {
                throw new InvalidArgumentException('В этом разделе уже существует организация с таким адресом.', 0, $error);
            }
            throw $error;
        }
    }

    /** @param array<int,string> $paths */
    public function updatePaths(array $paths, string $updatedAt): void
    {
        if ($paths === []) {
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE organization_units
             SET path = :path, updated_at = :updated_at
             WHERE id = :id'
        );

        try {
            foreach ($paths as $id => $path) {
                $statement->execute([
                    'path' => $path,
                    'updated_at' => $updatedAt,
                    'id' => $id,
                ]);
            }
        } catch (PDOException $error) {
            if (self::isUniqueViolation($error)) {
                throw new InvalidArgumentException('Перемещение создаёт конфликт адресов организаций.', 0, $error);
            }
            throw $error;
        }
    }

    /** @param list<OrganizationUnit> $units */
    public function updateStatuses(array $units, string $status, string $updatedAt): void
    {
        if ($units === []) {
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE organization_units
             SET status = :status, updated_at = :updated_at
             WHERE id = :id'
        );
        foreach ($units as $unit) {
            $statement->execute([
                'status' => $status,
                'updated_at' => $updatedAt,
                'id' => $unit->id,
            ]);
        }
    }

    private static function isUniqueViolation(PDOException $error): bool
    {
        $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
        return in_array($sqlState, ['23000', '23505'], true);
    }

    private function hydrate(array $row): OrganizationUnit
    {
        $type = trim((string) ($row['unit_type'] ?? ''));
        $status = trim((string) ($row['status'] ?? ''));

        if ($type === '' || $status === '') {
            throw new RuntimeException(
                'Организационная единица содержит некорректные данные.'
            );
        }

        return new OrganizationUnit(
            id: (int) $row['id'],
            publicId: (string) $row['public_id'],
            siteKey: (string) $row['site_key'],
            parentId: isset($row['parent_id'])
                ? (int) $row['parent_id']
                : null,
            type: $type,
            status: $status,
            slug: (string) $row['slug'],
            path: (string) $row['path'],
            name: (string) $row['name'],
            shortName: isset($row['short_name'])
                && $row['short_name'] !== ''
                ? (string) $row['short_name']
                : null,
            legalName: isset($row['legal_name'])
                && $row['legal_name'] !== ''
                ? (string) $row['legal_name']
                : null,
            descriptionHtml: (string) (
                $row['description_html'] ?? ''
            ),
            sortOrder: (int) ($row['sort_order'] ?? 0),
        );
    }
}
