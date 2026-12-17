<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use PDO;

/**
 * Явный контракт миграции SQL-хранилища.
 *
 * Старые миграции без этого интерфейса поддерживаются SQL-адаптером
 * через проверку сигнатуры их метода up().
 */
interface SqlMigration extends Migration
{
    public function up(PDO $pdo, string $driver): void;
}
