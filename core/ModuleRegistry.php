<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use RuntimeException;

final class ModuleRegistry
{
    /** @param array<string,ModuleManifest> $modules */
    private function __construct(private readonly array $modules)
    {
    }

    public static function boot(string $modulesRoot): self
    {
        if (!is_dir($modulesRoot) || is_link($modulesRoot)) {
            throw new RuntimeException('Modules directory is missing or unsafe.');
        }

        $modules = [];
        $entries = scandir($modulesRoot);
        if ($entries === false) {
            throw new RuntimeException('Unable to scan modules directory.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $dir = $modulesRoot . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }

            $manifestPath = $dir . DIRECTORY_SEPARATOR . 'module.json';
            if (!is_file($manifestPath)) {
                continue;
            }

            $manifest = ModuleManifest::load($manifestPath);
            if (isset($modules[$manifest->id()])) {
                throw new RuntimeException('Duplicate module id: ' . $manifest->id());
            }

            $modules[$manifest->id()] = $manifest;
        }

        ksort($modules, SORT_STRING);
        $registry = new self($modules);
        $registry->ordered();
        return $registry;
    }

    /** @return array<string,ModuleManifest> */
    public function all(): array
    {
        return $this->modules;
    }

    /** @return array<string,ModuleManifest> Зависимости предшествуют потребителям. */
    public function ordered(): array
    {
        $ordered = [];
        $visiting = [];
        $visit = function (string $id) use (&$visit, &$ordered, &$visiting): void {
            if (isset($ordered[$id])) {
                return;
            }
            if (isset($visiting[$id])) {
                throw new RuntimeException('Цикл зависимостей модулей: ' . implode(' → ', [...array_keys($visiting), $id]));
            }
            $manifest = $this->get($id);
            if ($manifest === null) {
                throw new RuntimeException("Не найдена зависимость модуля: {$id}.");
            }
            $visiting[$id] = true;
            foreach ($manifest->dependencies() as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$id]);
            $ordered[$id] = $manifest;
        };
        foreach (array_keys($this->modules) as $id) {
            $visit($id);
        }
        return $ordered;
    }

    /** @return array<string,ModuleManifest> */
    public function active(array $disabled = []): array
    {
        foreach ($disabled as $id) {
            if (!is_string($id) || !$this->get($id)?->disableable()) {
                throw new RuntimeException('Отключение модуля не предусмотрено его контрактом.');
            }
        }
        $active = array_diff_key($this->ordered(), array_fill_keys($disabled, true));
        foreach ($active as $manifest) {
            foreach ($manifest->dependencies() as $dependency) {
                if (!isset($active[$dependency])) {
                    throw new RuntimeException("Отключена обязательная зависимость {$dependency} модуля " . $manifest->id());
                }
            }
        }
        return $active;
    }

    public function get(string $id): ?ModuleManifest
    {
        return $this->modules[$id] ?? null;
    }
}
