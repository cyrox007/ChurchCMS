<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Проверка до загрузки конфигурации, автозагрузчика и нового синтаксиса.
 * Этот файл и точки входа должны оставаться читаемыми в PHP 8.3–8.5.
 */
final class PlatformRequirements
{
    public const PHP_MIN = '8.6.0';

    public static function supported(?string $version = null): bool
    {
        return version_compare($version ?? PHP_VERSION, self::PHP_MIN, '>=');
    }

    public static function enforce(): void
    {
        if (self::supported()) {
            return;
        }

        $message = 'ChurchCMS требует PHP ' . self::PHP_MIN
            . ' или новее. Текущая версия: ' . PHP_VERSION
            . '. Обновите интерпретатор CLI и веб-сервера до обновления приложения.';
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            fwrite(STDERR, $message . PHP_EOL);
            exit(1);
        }

        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $message;
        exit(1);
    }
}
