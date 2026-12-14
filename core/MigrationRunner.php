<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner implements StorageMigrations
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly string $root,
    ) {
    }

    /**
     * @return list<string> applied migration ids
     */
    public function migrate(): array
    {
        $pdo = $this->database->connection();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $this->ensureTable($pdo, $driver);
        $applied = $this->applied($pdo);
        $migrations = $this->discover();
        $executed = [];

        foreach ($migrations as $migration) {
            $id = $migration->id();
            if (isset($applied[$id])) {
                continue;
            }

            // MySQL фиксирует DDL неявно, поэтому внешняя транзакция вокруг CREATE/ALTER
            // приводит к попытке commit уже завершённой транзакции.
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $migration->up($pdo, $driver);

                $statement = $pdo->prepare(
                    'INSERT INTO churchcms_migrations (migration_id, applied_at) VALUES (:id, :applied_at)'
                );
                $statement->execute([
                    'id' => $id,
                    'applied_at' => gmdate('Y-m-d H:i:s'),
                ]);

                if ($transactional) {
                    $pdo->commit();
                }

                $executed[] = $id;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new RuntimeException("Migration failed: {$id}", 0, $e);
            }
        }

        return $executed;
    }

    /**
     * Validate all discoverable migration files without connecting to the database.
     *
     * @return list<string> migration ids in execution order
     */
    public function validate(): array
    {
        return array_map(
            static fn(Migration $migration): string => $migration->id(),
            $this->discover(),
        );
    }

    /**
     * @return list<string> идентификаторы уже применённых миграций
     */
    public function appliedIds(): array
    {
        $pdo = $this->database->connection();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->ensureTable($pdo, $driver);

        return array_keys($this->applied($pdo));
    }

    /**
     * @return list<string> идентификаторы ожидающих миграций
     */
    public function pendingIds(): array
    {
        $applied = array_fill_keys($this->appliedIds(), true);
        $pending = [];

        foreach ($this->discover() as $migration) {
            if (!isset($applied[$migration->id()])) {
                $pending[] = $migration->id();
            }
        }

        return $pending;
    }

    /**
     * Применяет только явно перечисленные обратимые миграции.
     *
     * Весь набор проверяется до первого изменения БД. При сбое текущая
     * миграция получает down() даже если запись о ней ещё не попала в
     * churchcms_migrations. Уже завершённые миграции откатываются в
     * обратном порядке.
     *
     * @param list<string> $migrationIds
     * @return list<string> идентификаторы в фактическом порядке применения
     */
    public function applyReversible(array $migrationIds): array
    {
        if ($migrationIds === []) {
            return [];
        }

        $pdo = $this->database->connection();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->ensureTable($pdo, $driver);

        $available = [];
        foreach ($this->discover() as $migration) {
            $available[$migration->id()] = $migration;
        }

        $applied = $this->applied($pdo);
        $selected = [];

        foreach ($migrationIds as $id) {
            if (!is_string($id) || $id === '') {
                throw new RuntimeException(
                    'Список применения содержит некорректный идентификатор миграции.'
                );
            }

            if (isset($selected[$id])) {
                continue;
            }

            $migration = $available[$id] ?? null;
            if (!$migration instanceof Migration) {
                throw new RuntimeException(
                    "Миграция для применения не найдена: {$id}"
                );
            }

            if (isset($applied[$id])) {
                throw new RuntimeException(
                    "Миграция уже применена: {$id}"
                );
            }

            if (!$migration instanceof ReversibleMigration) {
                throw new RuntimeException(
                    "Миграция не поддерживает безопасный откат: {$id}"
                );
            }

            $selected[$id] = $migration;
        }

        uksort(
            $selected,
            static fn(string $left, string $right): int =>
                strcmp($left, $right),
        );

        $executed = [];

        foreach ($selected as $id => $migration) {
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $migration->up($pdo, $driver);

                $statement = $pdo->prepare(
                    'INSERT INTO churchcms_migrations '
                    . '(migration_id, applied_at) '
                    . 'VALUES (:id, :applied_at)'
                );
                $statement->execute([
                    'id' => $id,
                    'applied_at' => gmdate('Y-m-d H:i:s'),
                ]);

                if ($transactional) {
                    $pdo->commit();
                }

                $executed[] = $id;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $rollbackErrors = [];

                if (!$transactional) {
                    try {
                        $migration->down($pdo, $driver);
                    } catch (Throwable $rollbackError) {
                        $rollbackErrors[] =
                            "{$id}: " . $rollbackError->getMessage();
                    }
                }

                if ($executed !== []) {
                    try {
                        $this->rollback($executed);
                    } catch (Throwable $rollbackError) {
                        $rollbackErrors[] =
                            $rollbackError->getMessage();
                    }
                }

                if ($rollbackErrors !== []) {
                    throw new RuntimeException(
                        'Миграция завершилась ошибкой, а автоматический '
                        . 'возврат схемы выполнен не полностью: '
                        . implode('; ', $rollbackErrors),
                        0,
                        $error,
                    );
                }

                throw new RuntimeException(
                    "Не удалось применить обратимую миграцию: {$id}. "
                    . 'Схема возвращена в исходное состояние.',
                    0,
                    $error,
                );
            }
        }

        return $executed;
    }

    /**
     * Откатывает только явно перечисленные применённые обратимые миграции.
     *
     * Перед первым изменением БД весь набор проверяется целиком: миграции должны
     * существовать, быть применены и реализовывать ReversibleMigration.
     *
     * @param list<string> $migrationIds
     * @return list<string> идентификаторы в фактическом порядке отката
     */
    public function rollback(array $migrationIds): array
    {
        if ($migrationIds === []) {
            return [];
        }

        $pdo = $this->database->connection();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->ensureTable($pdo, $driver);

        $available = [];
        foreach ($this->discover() as $migration) {
            $available[$migration->id()] = $migration;
        }

        $applied = $this->applied($pdo);
        $selected = [];

        foreach ($migrationIds as $id) {
            if (!is_string($id) || $id === '') {
                throw new RuntimeException('Список отката содержит некорректный идентификатор миграции.');
            }

            if (isset($selected[$id])) {
                continue;
            }

            $migration = $available[$id] ?? null;
            if (!$migration instanceof Migration) {
                throw new RuntimeException("Миграция для отката не найдена: {$id}");
            }

            if (!isset($applied[$id])) {
                throw new RuntimeException("Нельзя откатить неприменённую миграцию: {$id}");
            }

            if (!$migration instanceof ReversibleMigration) {
                throw new RuntimeException("Миграция не поддерживает безопасный откат: {$id}");
            }

            $selected[$id] = $migration;
        }

        uksort(
            $selected,
            static fn(string $left, string $right): int => strcmp($right, $left),
        );

        $rolledBack = [];

        foreach ($selected as $id => $migration) {
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $migration->down($pdo, $driver);

                $statement = $pdo->prepare(
                    'DELETE FROM churchcms_migrations WHERE migration_id = :id'
                );
                $statement->execute(['id' => $id]);

                if ($transactional) {
                    $pdo->commit();
                }

                $rolledBack[] = $id;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new RuntimeException("Не удалось откатить миграцию: {$id}", 0, $e);
            }
        }

        return $rolledBack;
    }

    /**
     * @return list<Migration>
     */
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
                throw new RuntimeException("Migration file must return Migration: {$file}");
            }

            $id = $migration->id();
            if (preg_match('/^[0-9]{8}_[0-9]{6}_[a-z0-9_]{1,80}$/D', $id) !== 1) {
                throw new RuntimeException("Invalid migration id: {$id}");
            }

            if (isset($ids[$id])) {
                throw new RuntimeException("Duplicate migration id: {$id}");
            }

            $ids[$id] = true;
            $migrations[] = $migration;
        }

        usort(
            $migrations,
            static fn(Migration $a, Migration $b): int => strcmp($a->id(), $b->id()),
        );

        return $migrations;
    }

    private function ensureTable(PDO $pdo, string $driver): void
    {
        $sql = match ($driver) {
            'pgsql' => <<<'SQL'
CREATE TABLE IF NOT EXISTS churchcms_migrations (
    migration_id VARCHAR(128) PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL
)
SQL,
            'mysql' => <<<'SQL'
CREATE TABLE IF NOT EXISTS churchcms_migrations (
    migration_id VARCHAR(128) PRIMARY KEY,
    applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            default => throw new RuntimeException("Unsupported migration driver: {$driver}"),
        };

        $pdo->exec($sql);
    }

    /**
     * @return array<string,true>
     */
    private function applied(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT migration_id FROM churchcms_migrations ORDER BY migration_id')->fetchAll();
        $result = [];

        foreach ($rows as $row) {
            $id = (string) ($row['migration_id'] ?? '');
            if ($id !== '') {
                $result[$id] = true;
            }
        }

        return $result;
    }
}
