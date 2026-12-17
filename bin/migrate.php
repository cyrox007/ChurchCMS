#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\MigrationRunner;
use ChurchCMS\Core\SqlMigrationExecutor;

$root = dirname(__DIR__);
require $root . '/core.php';

try {
    $runner = new MigrationRunner(
        new SqlMigrationExecutor(DatabaseManager::getInstance()),
        $root,
    );
    $command = $argv[1] ?? 'migrate';

    if ($command === 'validate') {
        $migrations = $runner->validate();
        echo sprintf("Проверка миграций завершена: %d шт.", count($migrations)) . PHP_EOL;
        exit(0);
    }

    if ($command !== 'migrate') {
        fwrite(STDERR, "Использование: php bin/migrate.php [migrate|validate]" . PHP_EOL);
        exit(2);
    }

    $applied = $runner->migrate();

    if ($applied === []) {
        echo "Нет ожидающих миграций." . PHP_EOL;
        exit(0);
    }

    foreach ($applied as $id) {
        echo "Применена: {$id}" . PHP_EOL;
    }

    echo "Применение миграций завершено." . PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, "Ошибка миграции: {$error->getMessage()}" . PHP_EOL);
    exit(1);
}
