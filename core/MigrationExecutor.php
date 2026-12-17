<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

/**
 * Адаптер исполнения и учёта миграций конкретного хранилища.
 *
 * Контракт не раскрывает внутреннее устройство конкретного адаптера.
 */
interface MigrationExecutor
{
    public function supports(Migration $migration): bool;

    /** @param list<Migration> $migrations
     *  @return list<string>
     */
    public function migrate(array $migrations): array;

    /** @return list<string> */
    public function appliedIds(): array;

    /** @param list<ReversibleMigration> $migrations
     *  @return list<string>
     */
    public function applyReversible(array $migrations): array;

    /** @param list<ReversibleMigration> $migrations
     *  @return list<string>
     */
    public function rollback(array $migrations): array;
}
