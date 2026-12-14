<?php

declare(strict_types=1);

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Modules\Organizations\OrganizationService;
use ChurchCMS\Modules\Saints\SaintCatalogService;
use ChurchCMS\Modules\Saints\SaintRepository;
use ChurchCMS\Modules\Saints\SaintService;
use InvalidArgumentException;
use PDOException;

require dirname(__DIR__) . '/core.php';

$router = \ChurchCMS\Core\Router::getInstance();
foreach ([
    \ChurchCMS\Modules\Saints\SaintsAdminController::class,
    \ChurchCMS\Modules\Saints\SaintsPublicController::class,
    \ChurchCMS\Modules\Saints\SaintsPublicApiController::class,
] as $class) {
    if ($router->createController($class) === $router->createController($class)) {
        throw new RuntimeException('Фабрика разделяет контроллер между вызовами.');
    }
}

$organizations = OrganizationService::fromDatabase();
$service = SaintService::fromDatabase();
$repository = SaintRepository::fromDatabase();
$catalog = SaintCatalogService::fromDatabase();

$siteKey = 'saints-smoke';
$root = $organizations->ensureSiteRoot('Тестовый приход святых', 'parish', $siteKey);
$chapelId = $organizations->create(
    name: 'Приписной храм',
    type: 'department',
    parentPublicId: $root->publicId,
    siteKey: $siteKey,
);

$publicId = $service->createDraft(
    ownerOrganizationPublicId: $chapelId,
    displayName: 'Святитель Тестовый',
    saintRank: 'святитель',
    secularName: 'Иоанн',
    commemorationText: '1 января',
    summary: 'Краткое житие.',
    biographyInput: '<p>Полное житие.</p><script>alert(1)</script>',
    sortOrder: 10,
    siteKey: $siteKey,
);

$record = $repository->find($publicId, $siteKey);
if (
    $record === null
    || $record->status !== 'draft'
    || $record->ownerOrganizationPublicId !== $chapelId
    || $record->saintRank !== 'святитель'
    || str_contains($record->biographyHtml, '<script')
) {
    fwrite(STDERR, "Черновик карточки святого сохранён некорректно.\n");
    exit(1);
}

if ($catalog->index($siteKey) !== []) {
    fwrite(STDERR, "Черновик карточки святого попал в публичный каталог.\n");
    exit(1);
}


$migrationId = '20261214_160000_add_saints_edit_version';
$runner = new \ChurchCMS\Core\MigrationRunner(DatabaseManager::getInstance(), dirname(__DIR__));
if ($record->editVersion !== 1 || $runner->rollback([$migrationId]) !== [$migrationId]
    || $runner->migrate() !== [$migrationId] || $runner->migrate() !== []) {
    throw new RuntimeException('Обратимый переход схемы или повтор миграции завершился неверно.');
}
if ($repository->find($publicId, $siteKey) != $record) {
    throw new RuntimeException('Возврат и повтор схемы изменили прежнюю запись или её связи.');
}
$checkVersion = DatabaseManager::getInstance()->connection()->prepare(
    'UPDATE saints SET edit_version = 0 WHERE site_key = :site_key AND public_id = :public_id'
);
try {
    $checkVersion->execute(['site_key' => $siteKey, 'public_id' => $publicId]);
    throw new RuntimeException('База разрешила неположительную версию записи.');
} catch (PDOException) {
}

$service->publish($publicId, $siteKey);
$page = $repository->publishedPage($siteKey, 0, 1);
if (count($page['items']) !== 1 || $page['items'][0]->publicId !== $publicId
    || $page['next_offset'] !== null || $repository->publishedPage($siteKey, 1, 1)['items'] !== []
    || $repository->publishedPage('saints-absent-site', 0, 1)['items'] !== []) {
    throw new RuntimeException('Нарушена постраничная выдача или область сайта.');
}
DatabaseManager::getInstance()->preflight(\ChurchCMS\Core\Config::get('database'));
if (DatabaseManager::getInstance()->atomic(static fn(): string => 'ok') !== 'ok') {
    throw new RuntimeException('Нарушен контракт атомарной операции.');
}
$list = $catalog->index($siteKey);
$detail = $catalog->detail($publicId, $siteKey);
if (
    count($list) !== 1
    || ($list[0]['public_id'] ?? '') !== $publicId
    || ($detail['display_name'] ?? '') !== 'Святитель Тестовый'
    || ($detail['biography_html'] ?? '') === ''
) {
    fwrite(STDERR, "Опубликованная карточка святого не попала в публичную проекцию.\n");
    exit(1);
}

$service->update(
    publicId: $publicId,
    ownerOrganizationPublicId: $root->publicId,
    displayName: 'Преподобный Тестовый',
    saintRank: 'преподобный',
    secularName: null,
    commemorationText: '2 января и 3 февраля',
    summary: 'Обновлённое краткое житие.',
    biographyInput: 'Безопасный обычный текст.',
    sortOrder: 5,
    siteKey: $siteKey,
);
$updated = $repository->find($publicId, $siteKey);
if (
    $updated === null
    || $updated->displayName !== 'Преподобный Тестовый'
    || $updated->ownerOrganizationPublicId !== $root->publicId
    || $updated->sortOrder !== 5
    || !str_contains($updated->biographyHtml, '<p>Безопасный обычный текст.</p>')
) {
    fwrite(STDERR, "Обновление карточки святого не сохранилось.\n");
    exit(1);
}


// Два независимых соединения прочитали одну и ту же версию.
$otherConnection = (new DatabaseManager())->connection();
$otherRepository = new SaintRepository($otherConnection);
$stale = $otherRepository->find($publicId, $siteKey);
if ($stale === null || $stale->editVersion !== $updated->editVersion || $updated->editVersion <= $record->editVersion) {
    throw new RuntimeException('Версия записи не увеличилась.');
}
$repository->setStatus($publicId, 'published', $siteKey, $updated->editVersion);
$winner = $repository->find($publicId, $siteKey);
if ($winner === null || $winner->editVersion !== $stale->editVersion + 1) {
    throw new RuntimeException('Версия успешного изменения не увеличилась.');
}
try {
    $otherRepository->setStatus($publicId, 'draft', $siteKey, $stale->editVersion);
    throw new RuntimeException('Устаревшая версия разрешила смену статуса.');
} catch (\ChurchCMS\Core\ConcurrentModification) {
}
try {
    $service->update(
        publicId: $publicId,
        ownerOrganizationPublicId: $root->publicId,
        displayName: 'Преподобный Тестовый',
        saintRank: 'преподобный',
        secularName: null,
        commemorationText: '2 января и 3 февраля',
        summary: 'Обновлённое краткое житие.',
        biographyInput: 'Безопасный обычный текст.',
        sortOrder: 5,
        siteKey: $siteKey,
        expectedVersion: $stale->editVersion,
    );
    throw new RuntimeException('Устаревшая версия разрешила изменение карточки.');
} catch (\ChurchCMS\Core\ConcurrentModification) {
}
$after = $otherRepository->find($publicId, $siteKey);
if ($after === null || $after != $winner) {
    throw new RuntimeException('Конфликт повредил успешно сохранённую запись.');
}

try {
    $otherRepository->setStatus($publicId, 'draft', 'foreign-233', $winner->editVersion);
    throw new RuntimeException('Разрешена запись вне области сайта.');
} catch (\ChurchCMS\Core\ConcurrentModification) {
}

$migration = require dirname(__DIR__) . '/modules/saints/migrations/20261214_160000_add_saints_edit_version.php';
try {
    $migration->down($otherConnection, (string) $otherConnection->getAttribute(PDO::ATTR_DRIVER_NAME));
    throw new LogicException('Разрешён разрушающий откат использованных версий.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'Откат уничтожит версии')) {
        throw $error;
    }
}
if ($otherRepository->find($publicId, $siteKey) != $winner) {
    throw new RuntimeException('Отказ отката изменил запись.');
}

$foreignRoot = $organizations->ensureSiteRoot(
    'Чужой приход святых',
    'parish',
    'saints-foreign',
);
try {
    $service->createDraft(
        ownerOrganizationPublicId: $foreignRoot->publicId,
        displayName: 'Недопустимая карточка',
        saintRank: null,
        secularName: null,
        commemorationText: null,
        summary: '',
        biographyInput: '',
        siteKey: $siteKey,
    );
    fwrite(STDERR, "Сервис разрешил владельца карточки святого из другого site_key.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

$pdo = DatabaseManager::getInstance()->connection();
$statement = $pdo->prepare(
    'UPDATE saints SET owner_organization_public_id = :owner
     WHERE site_key = :site_key AND public_id = :public_id'
);
try {
    $statement->execute([
        'owner' => $foreignRoot->publicId,
        'site_key' => $siteKey,
        'public_id' => $publicId,
    ]);
    fwrite(STDERR, "База разрешила владельца карточки святого из другого site_key.\n");
    exit(1);
} catch (PDOException) {
}

try {
    $service->createDraft(
        ownerOrganizationPublicId: $root->publicId,
        displayName: '',
        saintRank: null,
        secularName: null,
        commemorationText: null,
        summary: '',
        biographyInput: '',
        siteKey: $siteKey,
    );
    fwrite(STDERR, "Сервис разрешил пустое имя святого.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

$service->unpublish($publicId, $siteKey);
if ($catalog->detail($publicId, $siteKey) !== null || $catalog->index($siteKey) !== []) {
    fwrite(STDERR, "Снятая карточка святого осталась публичной.\n");
    exit(1);
}


$fixedClock = new \ChurchCMS\Core\Clock(static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-14T16:00:00+03:00'));
$fixedService = new SaintService($repository, \ChurchCMS\Modules\Organizations\OrganizationAccessService::fromDatabase(), $fixedClock);
$rolledBackId = null;
try {
    DatabaseManager::getInstance()->atomic(function () use ($fixedService, $root, $siteKey, $repository, &$rolledBackId): void {
        $rolledBackId = $fixedService->createDraft(
            ownerOrganizationPublicId: $root->publicId,
            displayName: 'Транзакционная проверка 233',
            saintRank: 'святитель',
            secularName: 'Иоанн',
            commemorationText: '1 января',
            summary: 'Краткое житие.',
            biographyInput: '<p>Полное житие.</p><script>alert(1)</script>',
            sortOrder: 10,
            siteKey: $siteKey,
        );
        if ($repository->find($rolledBackId, $siteKey)?->createdAt !== '2026-12-14 13:00:00') {
            throw new LogicException('Время создания не соответствует внедрённым часам UTC.');
        }
        throw new RuntimeException('rollback-fixture-233');
    });
    throw new LogicException('Транзакция не вернула ошибку сценария.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'rollback-fixture-233') {
        throw $error;
    }
}
if ($rolledBackId === null || $repository->find($rolledBackId, $siteKey) !== null) {
    throw new RuntimeException('При откате сохранилась часть составной операции.');
}
try {
    DatabaseManager::getInstance()->atomic(static fn() => DatabaseManager::getInstance()->atomic(static fn() => null));
    throw new LogicException('Вложенная операция разрешена.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'Вложенная атомарная операция')) {
        throw $error;
    }
}
if (DatabaseManager::getInstance()->connection()->inTransaction()) {
    throw new RuntimeException('После ошибки осталась открытая транзакция.');
}

echo "Saints smoke OK\n";
