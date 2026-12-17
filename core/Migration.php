<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Нейтральное описание миграции, не зависящее от типа хранилища.
 */
interface Migration
{
    public function id(): string;
}
