<?php

declare(strict_types=1);

use ChurchCMS\Core\ReversibleMigration;

return new class implements ReversibleMigration {
    public function id(): string
    {
        return '20261014_180000_add_publication_rubric_hierarchy';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if (!$this->hasHierarchy($pdo, $driver)) {
            $statements = match ($driver) {
                'pgsql' => [
                    'ALTER TABLE publication_categories ADD COLUMN parent_id BIGINT NULL REFERENCES publication_categories(id) ON DELETE SET NULL',
                    'ALTER TABLE publication_categories ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE publication_categories ADD COLUMN is_managed SMALLINT NOT NULL DEFAULT 0',
                    'CREATE INDEX publication_categories_parent_idx ON publication_categories (site_key, is_managed, parent_id, sort_order, name)',
                ],
                'mysql' => [
                    <<<'SQL'
ALTER TABLE publication_categories
    ADD COLUMN parent_id BIGINT UNSIGNED NULL,
    ADD COLUMN sort_order INT NOT NULL DEFAULT 0,
    ADD COLUMN is_managed SMALLINT NOT NULL DEFAULT 0,
    ADD KEY publication_categories_parent_idx (site_key, is_managed, parent_id, sort_order, name),
    ADD CONSTRAINT fk_publication_categories_parent
        FOREIGN KEY (parent_id) REFERENCES publication_categories(id) ON DELETE SET NULL
SQL,
                ],
            };
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }
        } else {
            // MySQL мог зафиксировать ALTER, но не успеть записать ID миграции.
            if ($this->isRecorded($pdo)) {
                return;
            }
            $this->assertFlat($pdo, true);
        }

        $pdo->exec('UPDATE publication_categories SET is_managed = 1');
    }

    public function down(PDO $pdo, string $driver): void
    {
        if (!$this->hasHierarchy($pdo, $driver)) {
            return;
        }

        // После отката старый код не сможет представить дерево, порядок или
        // различие управляемых и временных рубрик. Не уничтожаем эти данные.
        $this->assertFlat($pdo, !$this->isRecorded($pdo));
        $sql = match ($driver) {
            'pgsql' => 'ALTER TABLE publication_categories DROP COLUMN parent_id, DROP COLUMN sort_order, DROP COLUMN is_managed',
            'mysql' => 'ALTER TABLE publication_categories DROP FOREIGN KEY fk_publication_categories_parent, DROP INDEX publication_categories_parent_idx, DROP COLUMN parent_id, DROP COLUMN sort_order, DROP COLUMN is_managed',
        };
        $pdo->exec($sql);
    }

    private function isRecorded(PDO $pdo): bool
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM churchcms_migrations WHERE migration_id = :id');
        $statement->execute(['id' => $this->id()]);
        return (int) $statement->fetchColumn() !== 0;
    }

    private function assertFlat(PDO $pdo, bool $allowUninitialized): void
    {
        $invalid = (int) $pdo->query(
            'SELECT COUNT(*) FROM publication_categories WHERE parent_id IS NOT NULL OR sort_order IS NULL OR sort_order <> 0 OR is_managed IS NULL OR is_managed NOT IN (0, 1)'
        )->fetchColumn();
        $unmanaged = (int) $pdo->query(
            'SELECT COUNT(*) FROM publication_categories WHERE is_managed = 0'
        )->fetchColumn();
        $managed = (int) $pdo->query(
            'SELECT COUNT(*) FROM publication_categories WHERE is_managed = 1'
        )->fetchColumn();

        if ($invalid !== 0 || ($unmanaged !== 0 && (!$allowUninitialized || $managed !== 0))) {
            throw new RuntimeException('Обратный переход или повтор миграции уничтожит данные иерархии рубрик. Сначала сохраните исходную схему и данные.');
        }
    }

    private function hasHierarchy(PDO $pdo, string $driver): bool
    {
        $schema = match ($driver) {
            'pgsql' => 'current_schema()',
            'mysql' => 'DATABASE()',
            default => throw new RuntimeException("Неподдерживаемый драйвер миграции: {$driver}"),
        };
        $columns = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = 'publication_categories' AND column_name IN ('parent_id', 'sort_order', 'is_managed')"
        )->fetchColumn();
        $index = (int) $pdo->query(match ($driver) {
            'pgsql' => "SELECT COUNT(*) FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'publication_categories' AND indexname = 'publication_categories_parent_idx'",
            'mysql' => "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'publication_categories' AND index_name = 'publication_categories_parent_idx'",
        })->fetchColumn();
        $foreignKey = $driver === 'pgsql' ? 'publication_categories_parent_id_fkey' : 'fk_publication_categories_parent';
        $constraint = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = {$schema} AND table_name = 'publication_categories' AND constraint_name = '{$foreignKey}' AND constraint_type = 'FOREIGN KEY'"
        )->fetchColumn();

        if ($columns === 0 && $index === 0 && $constraint === 0) {
            return false;
        }
        if ($columns === 3 && $index > 0 && $constraint === 1) {
            return true;
        }
        throw new RuntimeException('Обнаружена несогласованная схема рубрик. Автоматическое изменение остановлено без удаления данных.');
    }
};
