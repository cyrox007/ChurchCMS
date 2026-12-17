<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Organizations;

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\HtmlSanitizer;
use ChurchCMS\Core\SiteProfileCatalog;
use ChurchCMS\Core\Slugger;
use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Core\Uuid;
use InvalidArgumentException;
use Throwable;

final class OrganizationService
{
    public function __construct(
        private readonly OrganizationStore $repository,
        private readonly StorageRuntime $storage,
    ) {
    }

    public static function fromDatabase(): self
    {
        $storage = DatabaseManager::getInstance();

        return new self(
            OrganizationRepository::fromDatabase(),
            $storage,
        );
    }

    public function ensureSiteRoot(
        string $name,
        string $profile,
        string $siteKey = 'default',
    ): OrganizationUnit {
        $existing = $this->repository->siteRoot($siteKey);
        if ($existing !== null) {
            return $existing;
        }

        if (!SiteProfileCatalog::exists($profile)) {
            throw new InvalidArgumentException('Неизвестный профиль сайта.');
        }

        $type = SiteProfileCatalog::organizationType($profile);
        if ($type === null) {
            throw new InvalidArgumentException('Для профиля не определён тип организации.');
        }

        try {
            return $this->storage->atomic(function () use ($name, $profile, $type, $siteKey): OrganizationUnit {
                $current = $this->repository->siteRoot($siteKey);
                if ($current !== null) {
                    return $current;
                }

                $publicId = $this->create(
                    name: $name,
                    type: $type,
                    parentPublicId: null,
                    slug: '',
                    siteKey: $siteKey,
                );
                $root = $this->repository->findByPublicId($publicId, $siteKey);
                if ($root === null) {
                    throw new \RuntimeException('Не удалось получить корневую организацию.');
                }

                $this->repository->registerSiteRoot(
                    $siteKey,
                    $root->id,
                    $profile,
                    gmdate('Y-m-d H:i:s'),
                );

                return $root;
            });
        } catch (Throwable $error) {
            $current = $this->repository->siteRoot($siteKey);
            if ($current !== null) {
                return $current;
            }
            throw $error;
        }
    }

    public function create(
        string $name,
        string $type,
        ?string $parentPublicId = null,
        string $slug = '',
        ?string $shortName = null,
        ?string $legalName = null,
        string $descriptionInput = '',
        int $sortOrder = 0,
        string $siteKey = 'default',
    ): string {
        $name = self::name($name);
        $type = self::type($type);
        $siteKey = self::siteKey($siteKey);
        $sortOrder = self::sortOrder($sortOrder);
        $shortName = self::optionalName(
            $shortName,
            255,
            'Краткое название',
        );
        $legalName = self::optionalName(
            $legalName,
            500,
            'Юридическое название',
        );

        $parent = null;
        if (
            $parentPublicId !== null
            && trim($parentPublicId) !== ''
        ) {
            $parent = $this->repository->findByPublicId(
                $parentPublicId,
                $siteKey,
            );

            if ($parent === null) {
                throw new InvalidArgumentException(
                    'Родительская организация не найдена.'
                );
            }
        }

        $siteRoot = $this->repository->siteRoot(
            $siteKey,
        );

        if ($siteRoot !== null && $parent === null) {
            $parent = $siteRoot;
        }

        if ($parent !== null && $parent->status !== 'active') {
            throw new InvalidArgumentException(
                'Нельзя добавить подразделение в архивированную организацию.'
            );
        }

        $slug = Slugger::fromText(
            trim($slug) === '' ? $name : $slug,
            'organization',
        );

        if ($slug === '' || strlen($slug) > 180) {
            throw new InvalidArgumentException(
                'Некорректный адрес организации.'
            );
        }

        $path = $parent === null
            ? '/' . $slug
            : rtrim($parent->path, '/') . '/' . $slug;

        if (strlen($path) > 700) {
            throw new InvalidArgumentException(
                'Организационная иерархия слишком глубока.'
            );
        }

        if (
            $this->repository->findByPath(
                $path,
                $siteKey,
            ) !== null
        ) {
            throw new InvalidArgumentException(
                'В этом разделе уже существует организация с таким адресом.'
            );
        }

        $publicId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        return $this->repository->create([
            'publicId' => $publicId,
            'siteKey' => $siteKey,
            'parentId' => $parent?->id,
            'type' => $type,
            'status' => 'active',
            'slug' => $slug,
            'path' => $path,
            'name' => $name,
            'shortName' => $shortName,
            'legalName' => $legalName,
            'descriptionHtml' => HtmlSanitizer::fromEditorInput($descriptionInput),
            'sortOrder' => $sortOrder,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

    }

    public function update(
        string $publicId,
        string $name,
        string $type,
        ?string $parentPublicId = null,
        string $slug = '',
        ?string $shortName = null,
        ?string $legalName = null,
        string $descriptionInput = '',
        int $sortOrder = 0,
        string $siteKey = 'default',
    ): void {
        self::assertUuid($publicId);
        $name = self::name($name);
        $type = self::type($type);
        $siteKey = self::siteKey($siteKey);
        $sortOrder = self::sortOrder($sortOrder);
        $shortName = self::optionalName($shortName, 255, 'Краткое название');
        $legalName = self::optionalName($legalName, 500, 'Юридическое название');
        $slug = Slugger::fromText(trim($slug) === '' ? $name : $slug, 'organization');

        if ($slug === '' || strlen($slug) > 180) {
            throw new InvalidArgumentException('Некорректный адрес организации.');
        }

        $this->storage->atomic(function () use (
            $publicId, $name, $type, $parentPublicId, $slug,
            $shortName, $legalName, $descriptionInput, $sortOrder, $siteKey,
        ): void {
            $unit = $this->requiredUnit($publicId, $siteKey);
            $root = $this->repository->siteRoot($siteKey);
            $parent = $this->parentUnit($parentPublicId, $siteKey);

            if ($root !== null && $unit->id !== $root->id && $parent === null) {
                $parent = $root;
            }
            if ($parent !== null && $parent->status !== 'active') {
                throw new InvalidArgumentException('Нельзя переместить организацию в архивированный раздел.');
            }
            if ($root !== null && $unit->id === $root->id && $parent !== null) {
                throw new InvalidArgumentException('Корневая организация сайта не может иметь родителя.');
            }
            if ($parent !== null) {
                if ($parent->id === $unit->id) {
                    throw new InvalidArgumentException('Организация не может быть родителем самой себя.');
                }
                if ($parent->path === $unit->path || str_starts_with($parent->path, $unit->path . '/')) {
                    throw new InvalidArgumentException('Нельзя переместить организацию внутрь её собственного подразделения.');
                }
            }

            $newPath = self::buildPath($parent?->path, $slug);
            $subtree = $this->repository->subtree($unit);
            $subtreeIds = array_fill_keys(
                array_map(static fn(OrganizationUnit $item): int => $item->id, $subtree),
                true,
            );
            $paths = [];

            foreach ($subtree as $item) {
                $suffix = $item->id === $unit->id ? '' : substr($item->path, strlen($unit->path));
                $candidate = $newPath . $suffix;
                self::assertPath($candidate);

                $existing = $this->repository->findByPath($candidate, $siteKey);
                if ($existing !== null && !isset($subtreeIds[$existing->id])) {
                    throw new InvalidArgumentException('Перемещение создаёт конфликт адресов организаций.');
                }
                if ($item->id !== $unit->id) {
                    $paths[$item->id] = $candidate;
                }
            }

            $now = gmdate('Y-m-d H:i:s');
            if ($paths !== []) {
                $this->repository->updatePaths($paths, $now);
            }

            $this->repository->update($unit, [
                'parentId' => $parent?->id,
                'type' => $type,
                'slug' => $slug,
                'path' => $newPath,
                'name' => $name,
                'shortName' => $shortName,
                'legalName' => $legalName,
                'descriptionHtml' => HtmlSanitizer::fromEditorInput($descriptionInput),
                'sortOrder' => $sortOrder,
                'updatedAt' => $now,
            ]);
        });
    }

    public function archiveSubtree(
        string $publicId,
        string $siteKey = 'default',
    ): void {
        $this->changeSubtreeStatus($publicId, 'archived', $siteKey, false);
    }

    public function restoreSubtree(
        string $publicId,
        string $siteKey = 'default',
    ): void {
        $this->changeSubtreeStatus($publicId, 'active', $siteKey, true);
    }

    private function changeSubtreeStatus(
        string $publicId,
        string $status,
        string $siteKey,
        bool $restoring,
    ): void {
        self::assertUuid($publicId);
        $siteKey = self::siteKey($siteKey);

        if (!in_array($status, ['active', 'archived'], true)) {
            throw new InvalidArgumentException('Некорректный статус организации.');
        }

        $this->storage->atomic(function () use ($publicId, $status, $siteKey, $restoring): void {
            $unit = $this->requiredUnit($publicId, $siteKey);

            if ($restoring && $unit->parentId !== null) {
                $parent = $this->repository->findById($unit->parentId, $siteKey);
                if ($parent === null || $parent->status !== 'active') {
                    throw new InvalidArgumentException('Сначала восстановите родительскую организацию.');
                }
            }

            $root = $this->repository->siteRoot($siteKey);
            if ($status === 'archived' && $root !== null && $root->id === $unit->id) {
                throw new InvalidArgumentException('Корневую организацию сайта нельзя архивировать.');
            }

            $this->repository->updateStatuses(
                $this->repository->subtree($unit),
                $status,
                gmdate('Y-m-d H:i:s'),
            );
        });
    }

    private function requiredUnit(
        string $publicId,
        string $siteKey,
    ): OrganizationUnit {
        $unit = $this->repository->findByPublicId(
            $publicId,
            $siteKey,
        );

        if ($unit === null) {
            throw new InvalidArgumentException(
                'Организация не найдена.'
            );
        }

        return $unit;
    }

    private function parentUnit(
        ?string $publicId,
        string $siteKey,
    ): ?OrganizationUnit {
        if (
            $publicId === null
            || trim($publicId) === ''
        ) {
            return null;
        }

        self::assertUuid($publicId);

        return $this->requiredUnit(
            $publicId,
            $siteKey,
        );
    }

    private static function buildPath(
        ?string $parentPath,
        string $slug,
    ): string {
        $path = $parentPath === null
            ? '/' . $slug
            : rtrim($parentPath, '/') . '/' . $slug;

        self::assertPath($path);

        return $path;
    }

    private static function assertPath(string $path): void
    {
        if ($path === '' || strlen($path) > 700) {
            throw new InvalidArgumentException(
                'Организационная иерархия слишком глубока.'
            );
        }
    }

    private static function assertUuid(string $value): void
    {
        if (
            preg_match(
                '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di',
                $value,
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Некорректный public ID организации.'
            );
        }
    }

    private static function name(string $value): string
    {
        $value = trim($value);
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : strlen($value);

        if ($value === '' || $length > 255) {
            throw new InvalidArgumentException(
                'Название организации обязательно и должно быть не длиннее 255 символов.'
            );
        }

        return $value;
    }

    private static function optionalName(
        ?string $value,
        int $limit,
        string $label,
    ): ?string {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : strlen($value);

        if ($length > $limit) {
            throw new InvalidArgumentException(
                $label . ' слишком длинное.'
            );
        }

        return $value;
    }

    private static function type(string $value): string
    {
        $value = trim($value);

        if (
            preg_match(
                '/^[a-z][a-z0-9_.-]{1,63}$/D',
                $value,
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Некорректный тип организации.'
            );
        }

        return $value;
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
                'Некорректный идентификатор сайта.'
            );
        }

        return $value;
    }

    private static function sortOrder(int $value): int
    {
        if ($value < 0 || $value > 1000000) {
            throw new InvalidArgumentException(
                'Порядок организации вне допустимого диапазона.'
            );
        }

        return $value;
    }

}
