<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use Closure;
use PDO;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

/**
 * SQL-адаптер исполнения миграций и хранения журнала версий.
 */
final class SqlMigrationExecutor implements MigrationExecutor
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {
    }

    public function supports(Migration $migration): bool
    {
        return $migration instanceof SqlMigration
            || $this->hasSqlMethod($migration, 'up');
    }

    /**
     * @param list<Migration> $migrations
     * @return list<string>
     */
    public function migrate(array $migrations): array
    {
        foreach ($migrations as $migration) {
            if (!($migration instanceof Migration) || !$this->supports($migration)) {
                throw new RuntimeException(
                    'SQL-адаптер получил миграцию без SQL-операции up().',
                );
            }
        }

        $pdo = $this->database->connection();
        $driver = $this->database->backend()->sqlDriver();

        $this->ensureTable($pdo, $driver);
        $applied = $this->applied($pdo);
        $executed = [];

        foreach ($migrations as $migration) {
            $id = $migration->id();
            if (isset($applied[$id])) {
                continue;
            }

            // MySQL и MariaDB фиксируют DDL неявно, поэтому внешняя транзакция
            // вокруг CREATE/ALTER приводит к попытке commit уже закрытой транзакции.
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $this->runSqlMethod($migration, 'up', $pdo, $driver);

                $statement = $pdo->prepare(
                    'INSERT INTO churchcms_migrations (migration_id, applied_at) VALUES (:id, :applied_at)',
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

                throw new RuntimeException(
                    "Не удалось выполнить SQL-миграцию: {$id}",
                    0,
                    $error,
                );
            }
        }

        return $executed;
    }

    /** @return list<string> идентификаторы применённых миграций */
    public function appliedIds(): array
    {
        $pdo = $this->database->connection();
        $driver = $this->database->backend()->sqlDriver();
        $this->ensureTable($pdo, $driver);

        return array_keys($this->applied($pdo));
    }

    /**
     * @param list<ReversibleMigration> $migrations
     * @return list<string>
     */
    public function applyReversible(array $migrations): array
    {
        if ($migrations === []) {
            return [];
        }

        foreach ($migrations as $migration) {
            $this->assertReversibleSqlMigration($migration);
        }

        $pdo = $this->database->connection();
        $driver = $this->database->backend()->sqlDriver();
        $this->ensureTable($pdo, $driver);

        $applied = $this->applied($pdo);
        $selected = [];
        foreach ($migrations as $migration) {
            $id = $migration->id();
            if (isset($applied[$id])) {
                throw new RuntimeException("Миграция уже применена: {$id}");
            }
            $selected[$id] = $migration;
        }

        ksort($selected, SORT_STRING);
        $executed = [];

        foreach ($selected as $id => $migration) {
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $this->runSqlMethod($migration, 'up', $pdo, $driver);

                $statement = $pdo->prepare(
                    'INSERT INTO churchcms_migrations '
                    . '(migration_id, applied_at) '
                    . 'VALUES (:id, :applied_at)',
                );
                $statement->execute([
                    'id' => $id,
                    'applied_at' => gmdate('Y-m-d H:i:s'),
                ]);

                if ($transactional) {
                    $pdo->commit();
                }

                $executed[] = $migration;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $rollbackErrors = [];

                if (!$transactional) {
                    try {
                        $this->runSqlMethod($migration, 'down', $pdo, $driver);
                    } catch (Throwable $rollbackError) {
                        $rollbackErrors[] =
                            "{$id}: " . $rollbackError->getMessage();
                    }
                }

                if ($executed !== []) {
                    try {
                        $this->rollback($executed);
                    } catch (Throwable $rollbackError) {
                        $rollbackErrors[] = $rollbackError->getMessage();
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

        return array_map(
            static fn(ReversibleMigration $migration): string => $migration->id(),
            $executed,
        );
    }

    /**
     * @param list<ReversibleMigration> $migrations
     * @return list<string>
     */
    public function rollback(array $migrations): array
    {
        if ($migrations === []) {
            return [];
        }

        foreach ($migrations as $migration) {
            $this->assertReversibleSqlMigration($migration);
        }

        $pdo = $this->database->connection();
        $driver = $this->database->backend()->sqlDriver();
        $this->ensureTable($pdo, $driver);

        $applied = $this->applied($pdo);
        $selected = [];
        foreach ($migrations as $migration) {
            $id = $migration->id();
            if (!isset($applied[$id])) {
                throw new RuntimeException(
                    "Нельзя откатить неприменённую миграцию: {$id}",
                );
            }
            $selected[$id] = $migration;
        }

        krsort($selected, SORT_STRING);
        $rolledBack = [];

        foreach ($selected as $id => $migration) {
            $transactional = $driver !== 'mysql';

            try {
                if ($transactional) {
                    $pdo->beginTransaction();
                }

                $this->runSqlMethod($migration, 'down', $pdo, $driver);

                $statement = $pdo->prepare(
                    'DELETE FROM churchcms_migrations WHERE migration_id = :id',
                );
                $statement->execute(['id' => $id]);

                if ($transactional) {
                    $pdo->commit();
                }

                $rolledBack[] = $id;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new RuntimeException(
                    "Не удалось откатить миграцию: {$id}",
                    0,
                    $error,
                );
            }
        }

        return $rolledBack;
    }

    private function assertReversibleSqlMigration(
        ReversibleMigration $migration,
    ): void {
        if (!$this->supports($migration) || !$this->hasSqlMethod($migration, 'down')) {
            throw new RuntimeException(
                "Миграция не поддерживает безопасный откат: {$migration->id()}",
            );
        }
    }

    private function hasSqlMethod(Migration $migration, string $method): bool
    {
        if (!is_callable([$migration, $method])) {
            return false;
        }

        $parameters = (new ReflectionMethod($migration, $method))->getParameters();
        if (count($parameters) < 2) {
            return false;
        }

        $pdoType = $parameters[0]->getType();
        $driverType = $parameters[1]->getType();

        return $pdoType instanceof ReflectionNamedType
            && ltrim($pdoType->getName(), '\\') === PDO::class
            && $driverType instanceof ReflectionNamedType
            && $driverType->getName() === 'string';
    }

    private function runSqlMethod(
        Migration $migration,
        string $method,
        PDO $pdo,
        string $driver,
    ): void {
        if (!$this->hasSqlMethod($migration, $method)) {
            throw new RuntimeException(
                "SQL-миграция не предоставляет совместимый метод {$method}(): {$migration->id()}",
            );
        }

        $operation = Closure::fromCallable([$migration, $method]);
        $operation($pdo, $driver);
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
            default => throw new RuntimeException(
                "Неподдерживаемый драйвер миграций: {$driver}",
            ),
        };

        $pdo->exec($sql);
    }

    /** @return array<string,true> */
    private function applied(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT migration_id FROM churchcms_migrations ORDER BY migration_id',
        )->fetchAll();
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
