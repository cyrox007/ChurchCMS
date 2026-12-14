<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/** Снимок и контроль его полноты без зависимости вызывающего кода от драйвера. */
interface StorageBackup
{
    public function create(): array;
    public function verify(string $backupId): bool;
}
