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
            self::PostgreSQL, self::MySQL => true,
            default => false,
        };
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
        if ($tls === 'verify-full' && $this !== self::PostgreSQL) {
            // До #239 не допускаем непроверенный TLS вместо обещанной проверки сертификата.
            throw new RuntimeException('Проверяемый TLS для выбранного адаптера ещё не реализован.');
        }
    }

    public function assertBoundTo(mixed $binding): void
    {
        if ($binding !== null && $binding !== $this->value) {
            throw new RuntimeException('Смена основной СУБД требует переноса данных, а не изменения настроек.');
        }
    }
}
