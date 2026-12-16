<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class DatabaseManager implements StorageRuntime
{
    private static ?self $instance = null;
    private ?PDO $pdo = null;
    private ?DatabaseBackend $connectedBackend = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function backend(): DatabaseBackend
    {
        $backend = DatabaseBackend::select(Config::get('database.driver', 'pgsql'));
        $backend->assertBoundTo(Config::get('installation.database_backend'));
        self::assertInstallationBackend($backend, defined('CHURCHCMS_ROOT') ? CHURCHCMS_ROOT : dirname(__DIR__));
        return $backend;
    }

    public function connection(): PDO
    {
        $backend = $this->backend();
        $backend->assertAvailable();
        if ($this->pdo instanceof PDO) {
            if ($this->connectedBackend !== $backend) {
                throw new RuntimeException('Смена основного хранилища в текущем процессе запрещена.');
            }
            return $this->pdo;
        }

        $settings = Config::get('database', []);
        $pdo = self::openSql($backend, $settings);
        $root = defined('CHURCHCMS_ROOT') ? CHURCHCMS_ROOT : dirname(__DIR__);
        // Старую установку привязываем только после обнаружения её журнала миграций.
        if (Config::get('installation.completed', false) === true
            && !is_file($root . '/storage/.database-backend')) {
            try {
                $knownInstallation = $pdo->query('SELECT 1 FROM churchcms_migrations LIMIT 1')->fetchColumn() !== false;
            } catch (PDOException) {
                $knownInstallation = false;
            }
            if ($knownInstallation) {
                self::bindInstallationBackend($backend, $root);
            }
        }
        $this->pdo = $pdo;
        $this->connectedBackend = $backend;
        return $this->pdo;
    }

    /** Независимая от config привязка. Файл не содержит реквизитов подключения. */
    public static function assertInstallationBackend(DatabaseBackend $backend, string $root): void
    {
        $path = $root . '/storage/.database-backend';
        if (is_link(dirname($path)) || is_link($path)) {
            throw new RuntimeException('Небезопасный путь привязки основной базы.');
        }
        if (!file_exists($path)) {
            return;
        }
        if (!is_file($path)) {
            throw new RuntimeException('Повреждена привязка основной базы.');
        }
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Не удалось прочитать привязку основной базы.');
        }
        try {
            if (!flock($file, LOCK_SH)) {
                throw new RuntimeException('Не удалось прочитать привязку основной базы.');
            }
            $value = stream_get_contents($file, 128);
            $backend->assertBoundTo(is_string($value) ? trim($value) : '');
        } finally {
            fclose($file);
        }
    }

    /** После успешной подготовки структуры фиксирует тип основной базы. */
    public static function bindInstallationBackend(DatabaseBackend $backend, string $root): void
    {
        self::assertInstallationBackend($backend, $root);
        $path = $root . '/storage/.database-backend';
        if (is_file($path)) {
            return;
        }
        if (!is_dir(dirname($path)) || !is_writable(dirname($path))) {
            throw new RuntimeException('Служебный каталог недоступен для фиксации основной базы.');
        }
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            if (is_file($path)) {
                self::assertInstallationBackend($backend, $root);
                return;
            }
            throw new RuntimeException('Не удалось зафиксировать основную базу.');
        }
        try {
            if (!flock($file, LOCK_EX) || fwrite($file, $backend->value . PHP_EOL) !== strlen($backend->value . PHP_EOL) || !fflush($file)) {
                throw new RuntimeException('Не удалось записать привязку основной базы.');
            }
        } finally {
            fclose($file);
        }
    }

    /** Проверяет существующую БД до записи конфигурации, миграций и данных. */
    public function preflight(#[\SensitiveParameter] array $settings): void
    {
        $backend = DatabaseBackend::select($settings['driver'] ?? null);
        $backend->assertAvailable();
        $backend->validateSettings($settings);
        $pdo = self::openSql($backend, $settings);
        self::assertServer($pdo, $backend, $settings);
        self::assertSchemaRights($pdo, $backend, $settings['database']);
    }

    /**
     * Сохраняет автоматическое создание пустой БД, но только после
     * чтения версии, состояния сервера, наличия базы и полномочий.
     */
    public function prepareInstallation(#[\SensitiveParameter] array $settings): void
    {
        $backend = DatabaseBackend::select($settings['driver'] ?? null);
        $backend->assertAvailable();
        $backend->validateSettings($settings);
        try {
            $pdo = self::openSql($backend, $settings);
        } catch (RuntimeException) {
            $maintenance = $settings;
            $maintenance['database'] = $backend === DatabaseBackend::PostgreSQL ? 'postgres' : '';
            $server = self::openSql($backend, $maintenance);
            self::assertServer($server, $backend, $settings);
            $name = $settings['database'];

            if ($backend === DatabaseBackend::PostgreSQL) {
                $query = $server->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
                $query->execute(['name' => $name]);
                if ($query->fetchColumn() !== false) {
                    throw new RuntimeException('База уже существует, но подключение к ней не удалось.');
                }
                $allowed = $server->query('SELECT rolcreatedb OR rolsuper FROM pg_roles WHERE rolname = current_user')->fetchColumn();
                if (!self::truth($allowed)) {
                    throw new RuntimeException('Создайте пустую базу в панели хостинга: нет права CREATE DATABASE.');
                }
                $server->exec('CREATE DATABASE "' . $name . '"');
            } else {
                $query = $server->prepare('SELECT 1 FROM information_schema.schemata WHERE schema_name = :name');
                $query->execute(['name' => $name]);
                if ($query->fetchColumn() !== false) {
                    throw new RuntimeException('База уже существует, но подключение к ней не удалось.');
                }
                self::assertSchemaRights($server, $backend, $name);
                $server->exec('CREATE DATABASE ' . self::quoteSqlName($name) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            }
            $pdo = self::openSql($backend, $settings);
        }

        self::assertServer($pdo, $backend, $settings);
        self::assertSchemaRights($pdo, $backend, $settings['database']);
    }

    public function available(): bool
    {
        try {
            return $this->connection()->query('SELECT 1') !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /** Предметный сценарий не получает PDO или другой нативный клиент. */
    public function atomic(callable $operation): mixed
    {
        return $this->transaction(static fn(): mixed => $operation());
    }

    /** Совместимость существующего SQL-контура до перевода сценариев на контракты. */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->connection();
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Вложенная атомарная операция не допускается: используйте внешнюю границу транзакции.');
        }
        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            if (!$pdo->inTransaction()) {
                throw new RuntimeException('Сценарий нарушил границу транзакции. Не выполняйте DDL или commit внутри операции.');
            }
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function quoteSqlName(string $name): string
    {
        return chr(96) . $name . chr(96);
    }

    private static function openSql(DatabaseBackend $backend, #[\SensitiveParameter] array $settings): PDO
    {
        $backend->assertAvailable();
        $host = (string) ($settings['host'] ?? '127.0.0.1');
        $port = (int) ($settings['port'] ?? $backend->defaultPort());
        $database = (string) ($settings['database'] ?? '');
        $tls = $settings['tls'] ?? 'disabled';
        $ca = $backend->tlsCa($settings);
        // Подключение TCP: localhost у pdo_mysql может означать Unix-сокет,
        // который не проверяет имя сервера и не использует TLS.
        if ($backend !== DatabaseBackend::PostgreSQL && $host === 'localhost' && $tls === 'verify-full') {
            throw new RuntimeException('Для TLS укажите DNS-имя сервера или его IP вместо localhost.');
        }
        $dsn = match ($backend) {
            DatabaseBackend::PostgreSQL => "pgsql:host={$host};port={$port};dbname={$database}"
                . ($tls === 'verify-full' ? ';sslmode=verify-full' . ($ca !== null ? ';sslrootcert=' . $ca : '') : ''),
            DatabaseBackend::MySQL, DatabaseBackend::MariaDB => "mysql:host={$host};port={$port}"
                . ($database !== '' ? ";dbname={$database}" : '') . ';charset=utf8mb4',
            default => throw new RuntimeException('Нативный адаптер ещё не реализован.'),
        };
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if ($backend !== DatabaseBackend::PostgreSQL && $tls === 'verify-full') {
            $options[\Pdo\Mysql::ATTR_SSL_CA] = $ca;
            $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        try {
            $pdo = new PDO($dsn, (string) ($settings['username'] ?? ''), (string) ($settings['password'] ?? ''), $options);
            $backend->assertServerIdentity(
                (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
                (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
                $backend === DatabaseBackend::MariaDB, // Новый адаптер всегда проверяет минимальную версию.
            );
            if ($tls === 'verify-full' && $backend !== DatabaseBackend::PostgreSQL) {
                $row = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
                if (!is_array($row) || !is_string($row[1] ?? null) || $row[1] === '') {
                    throw new RuntimeException('Не подтверждено защищённое соединение с сервером.');
                }
            }
            if ($backend === DatabaseBackend::PostgreSQL) {
                $pdo->exec("SET client_encoding TO 'UTF8'");
                $pdo->exec("SET TIME ZONE 'UTC'");
            } else {
                $pdo->exec("SET time_zone = '+00:00'");
            }
            return $pdo;
        } catch (PDOException) {
            // DSN, пароль и сообщения сервера не передаются в HTML или журналы.
            throw new RuntimeException('Не удалось подключиться к выбранной базе данных.');
        }
    }

    private static function assertServer(PDO $pdo, DatabaseBackend $backend, #[\SensitiveParameter] array $settings): void
    {
        $backend->assertServerIdentity(
            (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
            (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        );

        if ($backend === DatabaseBackend::PostgreSQL) {
            if (strtoupper((string) $pdo->query('SHOW server_encoding')->fetchColumn()) !== 'UTF8') {
                throw new RuntimeException('Для новой установки PostgreSQL требуется кодировка UTF8.');
            }
            $row = $pdo->query("SELECT pg_is_in_recovery() AS recovery, current_setting('transaction_read_only') AS readonly")->fetch();
            if (!is_array($row) || self::truth($row['recovery']) || self::truth($row['readonly'])) {
                throw new RuntimeException('Требуется доступная для записи основная PostgreSQL.');
            }
            if (($settings['tls'] ?? 'disabled') === 'verify-full'
                && !self::truth($pdo->query('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()')->fetchColumn())) {
                throw new RuntimeException('Не подтверждено защищённое соединение с PostgreSQL.');
            }
        } else {
            // MariaDB не имеет переменной super_read_only, используемой MySQL.
            $sql = $backend === DatabaseBackend::MariaDB
                ? 'SELECT @@global.read_only AS readonly, 0 AS superreadonly'
                : 'SELECT @@global.read_only AS readonly, @@global.super_read_only AS superreadonly';
            $row = $pdo->query($sql)->fetch();
            if (!is_array($row) || self::truth($row['readonly']) || self::truth($row['superreadonly'])) {
                throw new RuntimeException('Требуется доступный для записи основной сервер ' . $backend->label() . '.');
            }
        }
    }

    private static function assertSchemaRights(PDO $pdo, DatabaseBackend $backend, string $database): void
    {
        if ($backend === DatabaseBackend::PostgreSQL) {
            $allowed = $pdo->query("SELECT has_schema_privilege(current_user, current_schema(), 'USAGE') AND has_schema_privilege(current_user, current_schema(), 'CREATE')")->fetchColumn();
            if (!self::truth($allowed)) {
                throw new RuntimeException('Нет необходимых прав USAGE и CREATE в схеме PostgreSQL.');
            }
            return;
        }

        // Для существующего SQL-адаптера проверяем прямые разрешения.
        // Сложные схемы наследования ролей не подменяем предположением о наличии прав.
        $required = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES'];
        $allowed = [];
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (!is_string($grant)
                || preg_match('/^GRANT (.+?) ON (\*\.\*|\x60?[A-Za-z0-9_]+\x60?\.\*) TO /i', $grant, $match) !== 1) {
                continue;
            }
            $scope = str_replace(chr(96), '', $match[2]);
            if ($scope !== '*.*' && $scope !== $database . '.*') {
                continue;
            }
            $privileges = array_map('trim', explode(',', strtoupper($match[1])));
            if (in_array('ALL PRIVILEGES', $privileges, true) || in_array('ALL', $privileges, true)) {
                return;
            }
            $allowed = array_merge($allowed, $privileges);
        }
        if (array_diff($required, $allowed) !== []) {
            throw new RuntimeException('Не подтверждены прямые права на создание и изменение структуры и данных выбранного SQL-сервера.');
        }
    }

    private static function truth(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true', 'on'], true);
    }
}
