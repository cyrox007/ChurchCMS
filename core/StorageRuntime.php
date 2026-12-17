<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/** Доступ к операциям хранилища без передачи нативного соединения предметному коду. */
interface StorageRuntime
{
    public function backend(): DatabaseBackend;

    /** Только чтение: проверка доступности и требований установки. */
    public function preflight(#[\SensitiveParameter] array $settings): void;

    public function available(): bool;

    /**
     * Одна атомарная операция внутри единственной основной БД.
     * Сценарий не управляет транзакцией самостоятельно, не выполняет DDL,
     * сетевые вызовы и необратимые внешние эффекты; вложенный atomic запрещён.
     */
    public function atomic(callable $operation): mixed;
}
