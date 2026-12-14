<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

interface StorageRestore
{
    public function restore(string $backupId): array;
}
