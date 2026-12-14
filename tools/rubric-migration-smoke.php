<?php

declare(strict_types=1);

use ChurchCMS\Core\Config;
use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\MigrationRunner;
use ChurchCMS\Core\UpdatePackageApplier;
use ChurchCMS\Core\UpdatePackageSignatureVerifier;
use ChurchCMS\Core\UpdatePackageStager;
use ChurchCMS\Modules\Publications\PublicationRepository;
use ChurchCMS\Modules\Publications\PublicationService;
use ChurchCMS\Modules\Publications\PublicationType;

// Сценарий меняет схему и файлы только одноразовой тестовой установки.
if (getenv('CHURCHCMS_RUBRIC_MIGRATION_SMOKE') !== '1') {
    throw new RuntimeException('Для сценария требуется отдельная тестовая установка.');
}

$root = dirname(__DIR__);
require $root . '/core.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $expected): void
{
    try {
        $action();
    } catch (Throwable $error) {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if (str_contains($cause->getMessage(), $expected)) {
                return;
            }
        }
        throw $error;
    }
    throw new RuntimeException('Ожидаемый отказ не произошёл: ' . $expected);
}

$db = DatabaseManager::getInstance();
$pdo = $db->connection();
$driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
$runner = new MigrationRunner($db, $root);
$id = '20261014_180000_add_publication_rubric_hierarchy';
$relative = 'modules/publications/migrations/' . $id . '.php';
$migrationPath = $root . '/' . $relative;
$schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
$columnCount = static fn(): int => (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = 'publication_categories' AND column_name IN ('parent_id', 'sort_order', 'is_managed')"
)->fetchColumn();
$recorded = static fn(): bool => in_array($id, $runner->appliedIds(), true);

check($columnCount() === 3 && $recorded(), 'Чистая установка не применила миграцию рубрик.');
check($runner->migrate() === [], 'Повтор чистой установки изменил историю.');

$publicId = PublicationService::fromDatabase()->createDraft(
    title: 'Проверка обновления рубрик',
    type: PublicationType::News,
    excerpt: 'Описание',
    bodyHtml: '<p>Текст</p>',
    categoryNames: ['Рубрика до обновления 196'],
    tagNames: [],
);
$publication = PublicationRepository::fromDatabase()->findByPublicId($publicId);
check($publication !== null, 'Не создана тестовая публикация.');
$statement = $pdo->prepare('SELECT category_id FROM publication_category_links WHERE publication_id = :id');
$statement->execute(['id' => $publication->id]);
$categoryId = (int) $statement->fetchColumn();
check($categoryId > 0, 'Не создана связь публикации и рубрики.');
$pdo->exec('UPDATE publication_categories SET is_managed = 1 WHERE id = ' . $categoryId);
$assertLegacyData = static function () use ($pdo, $categoryId, $publication): void {
    $name = $pdo->query('SELECT name FROM publication_categories WHERE id = ' . $categoryId)->fetchColumn();
    $links = $pdo->query('SELECT COUNT(*) FROM publication_category_links WHERE category_id = ' . $categoryId . ' AND publication_id = ' . $publication->id)->fetchColumn();
    check($name === 'Рубрика до обновления 196' && (int) $links === 1, 'Утрачена рубрика или связь публикации.');
};

$work = sys_get_temp_dir() . '/churchcms-rubric-migration-' . bin2hex(random_bytes(6));
$package = $work . '/package';
$staging = $work . '/staging';
$backups = $work . '/backups';
$originalApp = file_get_contents($root . '/config/app.php');
$originalLocal = file_get_contents($root . '/config/local.php');
$originalMigration = file_get_contents($migrationPath);
$version = (string) Config::get('app.version');
check(is_string($originalApp) && is_string($originalLocal) && is_string($originalMigration), 'Не прочитаны исходные файлы.');
$triggerCreated = false;
$dropFailure = static function () use ($pdo, $driver): void {
    if ($driver === 'pgsql') {
        $pdo->exec('DROP TRIGGER IF EXISTS rubric_smoke_failure ON publication_categories');
        $pdo->exec('DROP FUNCTION IF EXISTS rubric_smoke_failure()');
    } else {
        $pdo->exec('DROP TRIGGER IF EXISTS rubric_smoke_failure');
    }
};

try {
    // Воспроизводим схему до появления иерархии, сохраняя исходные строки и ID.
    check($runner->rollback([$id]) === [$id], 'Не возвращена прежняя схема.');
    check($columnCount() === 0 && !$recorded(), 'Остались поля или запись миграции.');
    $assertLegacyData();

    check(mkdir(dirname($package . '/' . $relative), 0700, true), 'Не создан каталог пакета.');
    check(mkdir($package . '/config', 0700), 'Не создан каталог конфигурации пакета.');
    check(rename($migrationPath, $package . '/' . $relative), 'Не подготовлена новая миграция пакета.');
    $newVersion = '999.0.196-ci';
    $newApp = str_replace("'version' => '{$version}'", "'version' => '{$newVersion}'", $originalApp, $count);
    check($count === 1, 'Не удалось подготовить версию тестового пакета.');
    file_put_contents($package . '/config/app.php', $newApp);

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    check($key !== false, 'Не создан тестовый ключ подписи.');
    $details = openssl_pkey_get_details($key);
    check(is_array($details), 'Не прочитан публичный ключ.');
    $local = require $root . '/config/local.php';
    $local['operations']['update_trusted_public_keys']['rubric-ci'] = $details['key'];
    file_put_contents($root . '/config/local.php', "<?php\nreturn " . var_export($local, true) . ";\n");
    Config::load($root . '/config/app.php');

    $files = [];
    foreach (['config/app.php', $relative] as $path) {
        $file = $package . '/' . $path;
        $files[] = ['path' => $path, 'bytes' => filesize($file), 'sha256' => hash_file('sha256', $file)];
    }
    $manifest = ['format' => 'churchcms-update-v1', 'from_version' => $version, 'version' => $newVersion, 'php_min' => '8.3', 'files' => $files, 'deleted_files' => []];
    check(openssl_sign(UpdatePackageSignatureVerifier::payload($manifest), $signature, $key, OPENSSL_ALGO_SHA256), 'Не подписан тестовый пакет.');
    $manifest['signature'] = ['algorithm' => 'openssl-sha256', 'key_id' => 'rubric-ci', 'value' => base64_encode($signature)];
    file_put_contents($package . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $stage = (new UpdatePackageStager($root, $staging))->stage($package)['id'];
    $applier = new UpdatePackageApplier($db, $root, $staging, $backups);

    // UPDATE выполняется после DDL: PostgreSQL откатывает транзакцию,
    // MySQL уже зафиксировал ALTER и должен вызвать down().
    $triggerCreated = true;
    if ($driver === 'pgsql') {
        $pdo->exec("CREATE FUNCTION rubric_smoke_failure() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'rubric-smoke-forced'; END; $$");
        $pdo->exec('CREATE TRIGGER rubric_smoke_failure BEFORE UPDATE ON publication_categories FOR EACH ROW EXECUTE FUNCTION rubric_smoke_failure()');
    } else {
        $pdo->exec("CREATE TRIGGER rubric_smoke_failure BEFORE UPDATE ON publication_categories FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rubric-smoke-forced'");
    }
    rejects(fn() => $applier->apply($stage), 'rubric-smoke-forced');
    check($columnCount() === 0 && !$recorded(), 'После отказа осталась новая схема или запись миграции.');
    check(!is_file($migrationPath) && file_get_contents($root . '/config/app.php') === $originalApp, 'Файлы обновления не возвращены.');
    check((string) Config::get('app.version') === $version, 'Версия не возвращена.');
    $assertLegacyData();
    $dropFailure();
    $triggerCreated = false;

    $result = $applier->apply($stage);
    check($result['migrations'] === 1 && $columnCount() === 3 && $recorded(), 'Повторное обновление не восстановило новую схему.');
    $assertLegacyData();
    check((int) $pdo->query('SELECT is_managed FROM publication_categories WHERE id = ' . $categoryId)->fetchColumn() === 1, 'Не сохранена управляемая рубрика.');
    check($runner->migrate() === [], 'Применённая миграция запущена повторно.');

    $pdo->exec('UPDATE publication_categories SET sort_order = 10 WHERE id = ' . $categoryId);
    rejects(fn() => $runner->rollback([$id]), 'уничтожит данные иерархии');
    check($columnCount() === 3 && $recorded() && (int) $pdo->query('SELECT sort_order FROM publication_categories WHERE id = ' . $categoryId)->fetchColumn() === 10, 'Отказ отката изменил данные.');
    $pdo->exec('UPDATE publication_categories SET sort_order = 0, is_managed = 0 WHERE id = ' . $categoryId);
    rejects(fn() => $runner->rollback([$id]), 'уничтожит данные иерархии');
    $pdo->exec('UPDATE publication_categories SET is_managed = 1 WHERE id = ' . $categoryId);
    $runner->rollback([$id]);
    $assertLegacyData();

    // Имитируем остановку после завершённого ALTER старой миграции,
    // когда инициализация строк и запись ID ещё не выполнены.
    $migration = require $migrationPath;
    $migration->up($pdo, $driver);
    $pdo->exec('UPDATE publication_categories SET is_managed = 0');
    check(!$recorded() && $columnCount() === 3, 'Не воспроизведено прерванное применение.');
    check($runner->migrate() === [$id] && $runner->migrate() === [], 'Повтор прерванной миграции не завершился идемпотентно.');
    $assertLegacyData();
    check((int) $pdo->query('SELECT is_managed FROM publication_categories WHERE id = ' . $categoryId)->fetchColumn() === 1, 'Не завершена инициализация прежних рубрик.');
    echo "Обновление, отказ после DDL, откат и повтор рубрик проверены.\n";
} finally {
    if ($triggerCreated) {
        $dropFailure();
    }
    file_put_contents($root . '/config/app.php', $originalApp);
    file_put_contents($root . '/config/local.php', $originalLocal);
    if (!is_file($migrationPath)) {
        file_put_contents($migrationPath, $originalMigration);
    }
    $pdo->exec('DELETE FROM publication_category_links WHERE category_id = ' . $categoryId);
    $pdo->exec('DELETE FROM publication_categories WHERE id = ' . $categoryId);
}
