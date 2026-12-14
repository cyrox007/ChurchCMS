<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/** Версионирование схемы либо индексов нативного адаптера. */
interface StorageMigrations
{
    public function validate(): array;
    public function migrate(): array;
    public function appliedIds(): array;
    public function pendingIds(): array;
}
