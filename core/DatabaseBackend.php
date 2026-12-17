<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use InvalidArgumentException;
use RuntimeException;

/** Один идентификатор основного хранилища; расширение не означает готовность адаптера. */
enum DatabaseBackend: string
{
    case PostgreSQL = 'pgsql';
    case MySQL = 'mysql';
    case MariaDB = 'mariadb';
    case MongoDB = 'mongodb';
    case Redis = 'redis';

    public static function select(mixed $value): self
    {
        $backend = is_string($value) ? self::tryFrom($value) : null;
        return $backend ?? throw new InvalidArgumentException('Неизвестный тип основного хранилища.');
    }

    public function label(): string
    {
        return match ($this) {
            self::PostgreSQL => 'PostgreSQL',
            self::MySQL => 'MySQL',
            self::MariaDB => 'MariaDB',
            self::MongoDB => 'MongoDB',
            self::Redis => 'Redis',
        };
    }

    public function extension(): string
    {
        return match ($this) {
            self::PostgreSQL => 'pdo_pgsql',
            self::MySQL, self::MariaDB => 'pdo_mysql',
            self::MongoDB => 'mongodb',
            self::Redis => 'redis',
        };
    }

    public function defaultPort(): int
    {
        return match ($this) {
            self::PostgreSQL => 5432,
            self::MySQL, self::MariaDB => 3306,
            self::MongoDB => 27017,
            self::Redis => 6379,
        };
    }

    public function implemented(): bool
    {
        return match ($this) {
            self::PostgreSQL, self::MySQL, self::MariaDB => true,
            default => false,
        };
    }

    /** Семейство PDO и исторических миграций не является идентификатором сервера. */
    public function sqlDriver(): string
    {
        return match ($this) {
            self::PostgreSQL => 'pgsql',
            self::MySQL, self::MariaDB => 'mysql',
            default => throw new RuntimeException('Выбрано нереляционное хранилище.'),
        };
    }

    public function minimumServerVersion(): string
    {
        return match ($this) {
            self::PostgreSQL => '16.0',
            self::MySQL => '8.0',
            self::MariaDB => '10.11',
            default => throw new RuntimeException('Выбрано нереляционное хранилище.'),
        };
    }

    public function assertServerIdentity(string $driver, string $version, bool $checkMinimum = true): void
    {
        $maria = stripos($version, 'MariaDB') !== false;
        $normalized = $maria ? preg_replace('/^5\.5\.5-/', '', $version) : $version;
        if ($driver !== $this->sqlDriver()
            || ($driver === 'mysql' && $maria !== ($this === self::MariaDB))
            || preg_match('/^[0-9]+(?:\.[0-9]+){1,2}/', $normalized, $match) !== 1
            || ($checkMinimum && version_compare($match[0], $this->minimumServerVersion(), '<'))) {
            throw new RuntimeException('Тип или версия сервера не соответствует выбранной СУБД.');
        }
    }

    public function available(): bool
    {
        return $this->implemented() && extension_loaded($this->extension());
    }

    public function assertAvailable(): void
    {
        if (!$this->implemented()) {
            throw new RuntimeException('Нативный адаптер ' . $this->label() . ' ещё не реализован.');
        }
        if (!$this->available()) {
            throw new RuntimeException('Для выбранной базы требуется расширение ' . $this->extension() . '.');
        }
    }

    /** Проверка конфигурации без подключения и без изменения файлов или данных. */
    public function validateSettings(#[\SensitiveParameter] array $settings): void
    {
        $host = $settings['host'] ?? null;
        $port = $settings['port'] ?? $this->defaultPort();
        $database = $settings['database'] ?? null;
        $user = $settings['username'] ?? null;
        $tls = $settings['tls'] ?? 'disabled';
        if (!is_string($host) || strlen($host) > 253
            || (filter_var($host, FILTER_VALIDATE_IP) === false
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*$/D', $host) !== 1)
            || !is_int($port) || $port < 1 || $port > 65535
            || !is_string($database) || preg_match('/^[A-Za-z0-9_]{1,63}$/D', $database) !== 1
            || !is_string($user) || trim($user) === ''
            || !is_string($settings['password'] ?? null)
            || !in_array($tls, ['disabled', 'verify-full'], true)
            || ($settings['topology'] ?? 'single-primary') !== 'single-primary'
        ) {
            throw new InvalidArgumentException('Некорректные параметры соединения, TLS или топологии базы.');
        }
        $this->tlsCa($settings);
    }

    /** Путь задаётся администратором сервера, а не загружается по сети. */
    public function tlsCa(#[\SensitiveParameter] array $settings): ?string
    {
        $mode = $settings['tls'] ?? 'disabled';
        if (!in_array($mode, ['disabled', 'verify-full'], true)) {
            throw new InvalidArgumentException('Некорректный режим TLS.');
        }
        if ($mode === 'disabled') {
            return null;
        }
        $ca = $settings['tls_ca'] ?? null;
        if ($ca === null || $ca === '') {
            if ($this === self::PostgreSQL) {
                return null; // Стандартное доверенное хранилище libpq.
            }
            throw new RuntimeException('Для проверяемого TLS требуется локальный CA-файл.');
        }
        if (!is_string($ca) || preg_match('~^(?:/|[A-Za-z]:/)[A-Za-z0-9_./-]+$~D', $ca) !== 1
            || !is_file($ca) || !is_readable($ca)) {
            throw new RuntimeException('Недоступен или некорректен локальный CA-файл TLS.');
        }
        return $ca;
    }

    public function assertBoundTo(mixed $binding): void
    {
        if ($binding !== null && $binding !== $this->value) {
            throw new RuntimeException('Смена основной СУБД требует переноса данных, а не изменения настроек.');
        }
    }
}
