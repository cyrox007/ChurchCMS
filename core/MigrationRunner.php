<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use RuntimeException;

/**
 * Общий координатор обнаружения и порядка миграций.
 *
 * Исполнение и журнал применённых версий делегируются адаптеру хранилища.
 */
final class MigrationRunner implements StorageMigrations
{
    public function __construct(
        private readonly MigrationExecutor $executor,
        private readonly string $root,
    ) {
    }

    /** @return list<string> идентификаторы применённых миграций */
    public function migrate(): array
    {
        return $this->executor->migrate($this->supportedMigrations());
    }

    /**
     * Проверяет все найденные миграции без подключения к хранилищу.
     *
     * @return list<string> идентификаторы в порядке выполнения
     */
    public function validate(): array
    {
        return array_map(
            static fn(Migration $migration): string => $migration->id(),
            $this->discover(),
        );
    }

    /** @return list<string> идентификаторы применённых миграций */
    public function appliedIds(): array
    {
        return $this->executor->appliedIds();
    }

    /** @return list<string> идентификаторы ожидающих миграций */
    public function pendingIds(): array
    {
        $applied = array_fill_keys($this->appliedIds(), true);
        $pending = [];

        foreach ($this->supportedMigrations() as $migration) {
            if (!isset($applied[$migration->id()])) {
                $pending[] = $migration->id();
            }
        }

        return $pending;
    }

    /**
     * Применяет только выбранные обратимые миграции.
     *
     * @param list<string> $migrationIds
     * @return list<string>
     */
    public function applyReversible(array $migrationIds): array
    {
        return $this->executor->applyReversible(
            $this->selectReversible($migrationIds, false),
        );
    }

    /**
     * Откатывает только выбранные обратимые миграции.
     *
     * @param list<string> $migrationIds
     * @return list<string>
     */
    public function rollback(array $migrationIds): array
    {
        return $this->executor->rollback(
            $this->selectReversible($migrationIds, true),
        );
    }

    /** @return list<Migration> */
    private function supportedMigrations(): array
    {
        return array_values(array_filter(
            $this->discover(),
            fn(Migration $migration): bool => $this->executor->supports($migration),
        ));
    }

    /**
     * @param list<string> $migrationIds
     * @return list<ReversibleMigration>
     */
    private function selectReversible(array $migrationIds, bool $reverse): array
    {
        if ($migrationIds === []) {
            return [];
        }

        $available = [];
        foreach ($this->discover() as $migration) {
            $available[$migration->id()] = $migration;
        }

        $selected = [];
        foreach ($migrationIds as $id) {
            if (!is_string($id) || $id === '') {
                throw new RuntimeException(
                    'Список миграций содержит некорректный идентификатор.',
                );
            }

            if (isset($selected[$id])) {
                continue;
            }

            $migration = $available[$id] ?? null;
            if (!($migration instanceof Migration)) {
                throw new RuntimeException("Миграция не найдена: {$id}");
            }

            if (!($migration instanceof ReversibleMigration)) {
                throw new RuntimeException(
                    "Миграция не поддерживает безопасный откат: {$id}",
                );
            }

            if (!$this->executor->supports($migration)) {
                throw new RuntimeException(
                    "Миграция не поддерживается выбранным адаптером: {$id}",
                );
            }

            $selected[$id] = $migration;
        }

        if ($reverse) {
            krsort($selected, SORT_STRING);
        } else {
            ksort($selected, SORT_STRING);
        }

        return array_values($selected);
    }

    /** @return list<Migration> */
    private function discover(): array
    {
        $paths = [];

        $global = $this->root . '/database/migrations';
        if (is_dir($global)) {
            foreach (glob($global . '/*.php') ?: [] as $file) {
                $paths[] = $file;
            }
        }

        foreach (glob($this->root . '/modules/*/migrations') ?: [] as $dir) {
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $paths[] = $file;
            }
        }

        sort($paths, SORT_STRING);

        $migrations = [];
        $ids = [];
        foreach ($paths as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }

            $migration = require $file;
            if (!$migration instanceof Migration) {
                throw new RuntimeException(
                    "Файл миграции должен возвращать объект Migration: {$file}",
                );
            }

            $id = $migration->id();
            if (preg_match('/^[0-9]{8}_[0-9]{6}_[a-z0-9_]{1,80}$/D', $id) !== 1) {
                throw new RuntimeException(
                    "Некорректный идентификатор миграции: {$id}",
                );
            }

            if (isset($ids[$id])) {
                throw new RuntimeException(
                    "Повторяется идентификатор миграции: {$id}",
                );
            }

            $ids[$id] = true;
            $migrations[] = $migration;
        }

        usort(
            $migrations,
            static fn(Migration $left, Migration $right): int =>
                strcmp($left->id(), $right->id()),
        );

        return $migrations;
    }
}
