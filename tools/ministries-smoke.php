<?php

declare(strict_types=1);

use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Modules\Ministries\MinistryCatalogService;
use ChurchCMS\Modules\Ministries\MinistryRepository;
use ChurchCMS\Modules\Ministries\MinistryService;
use ChurchCMS\Modules\Organizations\OrganizationService;
use InvalidArgumentException;
use PDOException;

require dirname(__DIR__) . '/core.php';

$router = \ChurchCMS\Core\Router::getInstance();
foreach ([
    \ChurchCMS\Modules\Ministries\MinistriesAdminController::class,
    \ChurchCMS\Modules\Ministries\MinistriesPublicController::class,
    \ChurchCMS\Modules\Ministries\MinistriesPublicApiController::class,
] as $class) {
    if ($router->createController($class) === $router->createController($class)) {
        throw new RuntimeException('Фабрика разделяет контроллер между вызовами.');
    }
}

$organizations = OrganizationService::fromDatabase();
$service = MinistryService::fromDatabase();
$repository = MinistryRepository::fromDatabase();
$catalog = MinistryCatalogService::fromDatabase();

$siteKey = 'ministries-smoke';
$root = $organizations->ensureSiteRoot(
    'Тестовый приход служений',
    'parish',
    $siteKey,
);
$departmentId = $organizations->create(
    name: 'Молодёжное служение',
    type: 'department',
    parentPublicId: $root->publicId,
    siteKey: $siteKey,
);

$publicId = $service->createDraft(
    ownerOrganizationPublicId: $departmentId,
    title: 'Молодёжный отдел',
    shortTitle: 'Молодёжь',
    leaderName: 'Иван Иванов',
    contactEmail: 'youth@example.test',
    contactPhone: '+7 900 000-00-00',
    summary: 'Работа с молодёжью прихода.',
    descriptionInput: '<p>Встречи каждую неделю.</p><script>alert(1)</script>',
    sortOrder: 20,
    siteKey: $siteKey,
);

$record = $repository->find($publicId, $siteKey);
if (
    $record === null
    || $record->status !== 'draft'
    || $record->ownerOrganizationPublicId !== $departmentId
    || $record->shortTitle !== 'Молодёжь'
    || str_contains($record->descriptionHtml, '<script')
) {
    fwrite(STDERR, "Черновик служения сохранён некорректно.\n");
    exit(1);
}

if ($catalog->index($siteKey) !== []) {
    fwrite(STDERR, "Черновик попал в публичный каталог.\n");
    exit(1);
}


$migrationId = '20261214_160000_add_ministries_edit_version';
$runner = new \ChurchCMS\Core\MigrationRunner(DatabaseManager::getInstance(), dirname(__DIR__));
if ($record->editVersion !== 1 || $runner->rollback([$migrationId]) !== [$migrationId]
    || $runner->migrate() !== [$migrationId] || $runner->migrate() !== []) {
    throw new RuntimeException('Обратимый переход схемы или повтор миграции завершился неверно.');
}
if ($repository->find($publicId, $siteKey) != $record) {
    throw new RuntimeException('Возврат и повтор схемы изменили прежнюю запись или её связи.');
}
$checkVersion = DatabaseManager::getInstance()->connection()->prepare(
    'UPDATE ministries SET edit_version = 0 WHERE site_key = :site_key AND public_id = :public_id'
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
    || $repository->publishedPage('ministries-absent-site', 0, 1)['items'] !== []) {
    throw new RuntimeException('Нарушена постраничная выдача или область сайта.');
}
$publicList = $catalog->index($siteKey);
$detail = $catalog->detail($publicId, $siteKey);
if (
    count($publicList) !== 1
    || ($publicList[0]['public_id'] ?? '') !== $publicId
    || ($detail['description_html'] ?? '') === ''
    || ($detail['leader_name'] ?? '') !== 'Иван Иванов'
) {
    fwrite(STDERR, "Опубликованное служение не попало в публичную проекцию.\n");
    exit(1);
}

$service->update(
    publicId: $publicId,
    ownerOrganizationPublicId: $root->publicId,
    title: 'Приходское молодёжное служение',
    shortTitle: null,
    leaderName: 'Пётр Петров',
    contactEmail: null,
    contactPhone: null,
    summary: 'Обновлённое описание.',
    descriptionInput: 'Безопасный обычный текст.',
    sortOrder: 5,
    siteKey: $siteKey,
);
$updated = $repository->find($publicId, $siteKey);
if (
    $updated === null
    || $updated->title !== 'Приходское молодёжное служение'
    || $updated->ownerOrganizationPublicId !== $root->publicId
    || $updated->sortOrder !== 5
    || !str_contains($updated->descriptionHtml, '<p>Безопасный обычный текст.</p>')
) {
    fwrite(STDERR, "Обновление служения не сохранилось.\n");
    exit(1);
}


// Два независимых соединения прочитали одну и ту же версию.
$otherConnection = (new DatabaseManager())->connection();
$otherRepository = new MinistryRepository($otherConnection);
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
        title: 'Приходское молодёжное служение',
        shortTitle: null,
        leaderName: 'Пётр Петров',
        contactEmail: null,
        contactPhone: null,
        summary: 'Обновлённое описание.',
        descriptionInput: 'Безопасный обычный текст.',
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

$migration = require dirname(__DIR__) . '/modules/ministries/migrations/20261214_160000_add_ministries_edit_version.php';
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
    'Чужой приход служений',
    'parish',
    'ministries-foreign',
);

try {
    $service->createDraft(
        ownerOrganizationPublicId: $foreignRoot->publicId,
        title: 'Недопустимое служение',
        shortTitle: null,
        leaderName: null,
        contactEmail: null,
        contactPhone: null,
        summary: '',
        descriptionInput: '',
        siteKey: $siteKey,
    );
    fwrite(STDERR, "Сервис разрешил владельца служения из другого site_key.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

$pdo = DatabaseManager::getInstance()->connection();
$statement = $pdo->prepare(
    'UPDATE ministries SET owner_organization_public_id = :owner
     WHERE site_key = :site_key AND public_id = :public_id'
);
try {
    $statement->execute([
        'owner' => $foreignRoot->publicId,
        'site_key' => $siteKey,
        'public_id' => $publicId,
    ]);
    fwrite(STDERR, "База разрешила владельца служения из другого site_key.\n");
    exit(1);
} catch (PDOException) {
}

$service->unpublish($publicId, $siteKey);
if ($catalog->detail($publicId, $siteKey) !== null || $catalog->index($siteKey) !== []) {
    fwrite(STDERR, "Снятое служение осталось публичным.\n");
    exit(1);
}

try {
    $service->createDraft(
        ownerOrganizationPublicId: $root->publicId,
        title: '',
        shortTitle: null,
        leaderName: null,
        contactEmail: null,
        contactPhone: null,
        summary: '',
        descriptionInput: '',
        siteKey: $siteKey,
    );
    fwrite(STDERR, "Сервис разрешил пустое название служения.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

try {
    $service->createDraft(
        ownerOrganizationPublicId: $root->publicId,
        title: 'Некорректный контакт',
        shortTitle: null,
        leaderName: null,
        contactEmail: 'not-an-email',
        contactPhone: null,
        summary: '',
        descriptionInput: '',
        siteKey: $siteKey,
    );
    fwrite(STDERR, "Сервис разрешил некорректный email.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

echo "Ministries smoke OK\n";
