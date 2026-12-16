<?php

declare(strict_types=1);

use ChurchCMS\Core\DatabaseBackend;
use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\StorageRuntime;

$root = dirname(__DIR__);
require_once $root . '/core/DatabaseBackend.php';
require_once $root . '/core/StorageRuntime.php';
require_once $root . '/core/DatabaseManager.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function denied(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException|RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

verify(array_map(static fn(DatabaseBackend $backend): string => $backend->value, DatabaseBackend::cases())
    === ['pgsql', 'mysql', 'mariadb', 'mongodb', 'redis'], 'Каталог основных баз неполон.');
verify(DatabaseBackend::PostgreSQL->defaultPort() === 5432, 'Неверный порт PostgreSQL.');
verify(DatabaseBackend::MySQL->defaultPort() === 3306, 'Неверный порт MySQL.');
verify(DatabaseBackend::MariaDB->extension() === 'pdo_mysql', 'Неверное расширение MariaDB.');
verify(DatabaseBackend::MongoDB->defaultPort() === 27017 && DatabaseBackend::Redis->defaultPort() === 6379, 'Неверный порт нереляционной БД.');
verify(DatabaseBackend::PostgreSQL->available() === extension_loaded('pdo_pgsql'), 'Неверная диагностика драйвера PostgreSQL.');
verify(DatabaseBackend::MySQL->available() === extension_loaded('pdo_mysql'), 'Неверная диагностика драйвера MySQL.');

$manager = new DatabaseManager();
verify($manager instanceof StorageRuntime, 'Нет контракта хранилища.');
foreach ([DatabaseBackend::MongoDB, DatabaseBackend::Redis] as $backend) {
    verify(!$backend->implemented() && !$backend->available(), 'Не реализованный адаптер отмечен доступным.');
    denied(fn() => $manager->prepareInstallation(['driver' => $backend->value]), 'Недоступный адаптер разрешил установку.');
}

denied(fn() => DatabaseBackend::select('sqlite'), 'Неизвестный тип базы принят.');
denied(fn() => DatabaseBackend::select(['pgsql']), 'Неверный тип идентификатора принят.');

$settings = [
    'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432,
    'database' => 'churchcms', 'username' => 'churchcms', 'password' => 'synthetic-only',
    'tls' => 'verify-full', 'topology' => 'single-primary',
];
DatabaseBackend::PostgreSQL->validateSettings($settings);
foreach ([
    ['host' => 'localhost;sslmode=disable'],
    ['port' => 0],
    ['port' => 65536],
    ['port' => '5432'],
    ['database' => 'db;drop'],
    ['username' => ''],
    ['tls' => 'unknown'],
    ['topology' => 'multi-primary'],
] as $bad) {
    denied(fn() => DatabaseBackend::PostgreSQL->validateSettings(array_replace($settings, $bad)), 'Небезопасные параметры приняты.');
}
verify(DatabaseBackend::MariaDB->implemented() && DatabaseBackend::MariaDB->available() === extension_loaded('pdo_mysql'), 'Неверная доступность MariaDB.');
verify(DatabaseBackend::MariaDB->sqlDriver() === 'mysql' && DatabaseBackend::MariaDB->value !== DatabaseBackend::MySQL->value, 'Семейство PDO подменяет идентификатор сервера.');
foreach ([
    [DatabaseBackend::PostgreSQL, 'pgsql', '16.4'],
    [DatabaseBackend::MySQL, 'mysql', '8.4.2'],
    [DatabaseBackend::MariaDB, 'mysql', '10.11.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', '5.5.5-10.11.8-MariaDB'],
] as [$backend, $driver, $version]) {
    $backend->assertServerIdentity($driver, $version);
}
foreach ([
    [DatabaseBackend::PostgreSQL, 'mysql', '8.4.2'],
    [DatabaseBackend::PostgreSQL, 'pgsql', '15.8'],
    [DatabaseBackend::MySQL, 'mysql', '10.11.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', '8.4.2'],
    [DatabaseBackend::MariaDB, 'mysql', '5.5.5-10.6.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', 'неизвестная версия'],
] as [$backend, $driver, $version]) {
    denied(fn() => $backend->assertServerIdentity($driver, $version), 'Принят чужой или неподдерживаемый сервер.');
}
foreach ([DatabaseBackend::MySQL, DatabaseBackend::MariaDB] as $backend) {
    denied(fn() => $backend->validateSettings($settings), 'Разрешён проверяемый TLS без CA.');
    denied(fn() => $backend->tlsCa(['tls' => 'verify-full', 'tls_ca' => 'https://example.test/ca.pem']), 'Разрешён внешний путь CA.');
    verify($backend->tlsCa(['tls' => 'disabled']) === null, 'Некорректная конфигурация TLS.');
}
$caFixture = sys_get_temp_dir() . '/churchcms-ca-fixture-' . bin2hex(random_bytes(6));
file_put_contents($caFixture, 'fixture-only');
try {
    foreach ([DatabaseBackend::MySQL, DatabaseBackend::MariaDB, DatabaseBackend::PostgreSQL] as $backend) {
        verify($backend->tlsCa(['tls' => 'verify-full', 'tls_ca' => $caFixture]) === $caFixture, 'Не принят локальный путь CA.');
    }
} finally {
    unlink($caFixture);
}

$fixture = sys_get_temp_dir() . '/churchcms-storage-binding-' . bin2hex(random_bytes(6));
mkdir($fixture . '/storage', 0700, true);
try {
    DatabaseManager::assertInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    DatabaseManager::bindInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    DatabaseManager::bindInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    verify(trim((string) file_get_contents($fixture . '/storage/.database-backend')) === 'pgsql', 'Тип основной базы не зафиксирован.');
    denied(fn() => DatabaseManager::assertInstallationBackend(DatabaseBackend::MySQL, $fixture), 'Разрешена смена основной базы.');
    denied(fn() => DatabaseManager::bindInstallationBackend(DatabaseBackend::Redis, $fixture), 'Разрешена перезапись привязки.');
    file_put_contents($fixture . '/storage/.database-backend', 'corrupted');
    denied(fn() => DatabaseManager::assertInstallationBackend(DatabaseBackend::PostgreSQL, $fixture), 'Принята повреждённая привязка.');
} finally {
    unlink($fixture . '/storage/.database-backend');
    rmdir($fixture . '/storage');
    rmdir($fixture);
}
require_once $root . '/core/Clock.php';
require_once $root . '/core/ConcurrentModification.php';

$clock = new \ChurchCMS\Core\Clock(static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-14T16:00:00+03:00'));
verify($clock->sqlTimestamp() === '2026-12-14 13:00:00', 'Нарушена нормализация времени UTC.');
verify($clock->now()->getTimezone()->getName() === 'UTC', 'Неверный часовой пояс.');
foreach ([1, '1', 2, '2'] as $value) {
    verify(\ChurchCMS\Core\ConcurrentModification::submitted($value, (int) $value) === (int) $value, 'Не принята актуальная версия.');
}
foreach ([null, [], true, false, 0, -1, 'abc', '2', 1.0, '1.2', '99999999999999999999999'] as $value) {
    denied(fn() => \ChurchCMS\Core\ConcurrentModification::submitted($value, 1), 'Принята некорректная или устаревшая версия.');
}
echo "Каталог СУБД, параметры, привязка, часы UTC и версии записей проверены.\n";
