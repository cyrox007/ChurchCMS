<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Маркер миграции, для которой адаптер хранилища поддерживает безопасный откат.
 *
 * Сам способ отката определяется конкретным адаптером.
 */
interface ReversibleMigration extends Migration
{
}
