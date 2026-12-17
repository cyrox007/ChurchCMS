<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Общий жизненный цикл миграций выбранного хранилища.
 */
interface StorageMigrations
{
    /** @return list<string> */
    public function validate(): array;

    /** @return list<string> */
    public function migrate(): array;

    /** @return list<string> */
    public function appliedIds(): array;

    /** @return list<string> */
    public function pendingIds(): array;

    /** @param list<string> $migrationIds
     *  @return list<string>
     */
    public function applyReversible(array $migrationIds): array;

    /** @param list<string> $migrationIds
     *  @return list<string>
     */
    public function rollback(array $migrationIds): array;
}
