<?php

declare(strict_types=1);

use ChurchCMS\Core\ReversibleMigration;

return new class implements ReversibleMigration {
    public function id(): string
    {
        return '20261214_160000_add_ministries_edit_version';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if ($this->exists($pdo, $driver)) {
            return;
        }
        $pdo->exec('ALTER TABLE ministries ADD COLUMN edit_version BIGINT NOT NULL DEFAULT 1, ADD CONSTRAINT ministries_edit_version_positive CHECK (edit_version >= 1)');
    }

    public function down(PDO $pdo, string $driver): void
    {
        if (!$this->exists($pdo, $driver)) {
            return;
        }
        if ((int) $pdo->query('SELECT COUNT(*) FROM ministries WHERE edit_version <> 1')->fetchColumn() !== 0) {
            throw new RuntimeException('Откат уничтожит версии изменённых записей; автоматическое удаление запрещено.');
        }
        $pdo->exec(match ($driver) {
            'pgsql' => 'ALTER TABLE ministries DROP COLUMN edit_version',
            'mysql' => stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false
                ? 'ALTER TABLE ministries DROP CONSTRAINT ministries_edit_version_positive, DROP COLUMN edit_version'
                : 'ALTER TABLE ministries DROP CHECK ministries_edit_version_positive, DROP COLUMN edit_version',
        });
    }

    private function exists(PDO $pdo, string $driver): bool
    {
        $schema = match ($driver) {
            'pgsql' => 'current_schema()',
            'mysql' => 'DATABASE()',
            default => throw new RuntimeException('Неподдерживаемый SQL-диалект.'),
        };
        return (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = 'ministries' AND column_name = 'edit_version'"
        )->fetchColumn() === 1;
    }
};
