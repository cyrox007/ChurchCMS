<?php

declare(strict_types=1);

use ChurchCMS\Core\ModuleManifest;
use ChurchCMS\Core\ModuleRegistry;
use ChurchCMS\Core\Router;

$root = dirname(__DIR__);
require_once $root . '/core/ModuleManifest.php';
require_once $root . '/core/ModuleRegistry.php';
require_once $root . '/core/RouteTemplate.php';
require_once $root . '/core/Router.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

/** @return list<string> */
function moduleNames(string $source): array
{
    $names = [];
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $name = ltrim($token[1], '\\');
            if (str_starts_with(strtolower($name), 'churchcms\\modules\\') || strtolower($name) === 'churchcms\\modules') {
                $names[] = $name;
            }
        }
    }
    return array_values(array_unique($names));
}

/** Имена нативных клиентов и исключений; строки и комментарии не учитываются. */
function nativeStorageReferences(string $source): array
{
    $references = [];
    foreach (token_get_all($source) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        $name = strtolower(ltrim($token[1], '\\'));
        if (in_array($name, ['pdo', 'pdoexception', 'mysqli', 'mysqli_sql_exception', 'redis', 'rediscluster', 'redisexception', 'mongodb'], true)
            || str_starts_with($name, 'pdo\\') || str_starts_with($name, 'mongodb\\')) {
            $references[] = $name;
        }
    }
    return array_values(array_unique($references));
}

/**
 * Возвращает прямые зависимости файла от PDO, SQL и конкретного диспетчера БД.
 * Комментарии исключаются, а обычный query() без признаков SQL не учитывается.
 *
 * @return list<string>
 */
function storageDependencyReferences(string $source): array
{
    $native = nativeStorageReferences($source);
    $usesPdo = array_filter(
        $native,
        static fn(string $name): bool => $name === 'pdo'
            || $name === 'pdoexception'
            || str_starts_with($name, 'pdo\\'),
    ) !== [];
    $usesDatabaseManager = false;
    $usesSql = false;
    $usesSqlApi = false;
    $usesTransaction = false;
    $tokens = token_get_all($source);

    foreach ($tokens as $index => $token) {
        if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $name = strtolower(ltrim($token[1], '\\'));
            if ($name === 'databasemanager' || str_ends_with($name, '\\databasemanager')) {
                $usesDatabaseManager = true;
            }
        }

        if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $literal = ltrim($token[1], " \t\n\r\0\x0B'\"");
            if (preg_match(
                '/^(?:SELECT\s+|INSERT\s+INTO\b|UPDATE\s+[A-Za-z_\x60"]|DELETE\s+FROM\b|CREATE\s+(?:TEMPORARY\s+)?TABLE\b|ALTER\s+TABLE\b|DROP\s+TABLE\b|SHOW\s+(?:TABLES|GRANTS|DATABASES|VARIABLES)\b|WITH\s+[A-Za-z_][A-Za-z0-9_]*\s+AS\b|REPLACE\s+INTO\b|TRUNCATE\s+TABLE\b|PRAGMA\b|LOCK\s+TABLES\b)/i',
                $literal,
            ) === 1) {
                $usesSql = true;
            }
        }

        if (!in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            continue;
        }

        for ($next = $index + 1; $next < count($tokens); $next++) {
            $candidate = $tokens[$next];
            if (is_array($candidate) && in_array($candidate[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (!is_array($candidate) || $candidate[0] !== T_STRING) {
                break;
            }

            $method = strtolower($candidate[1]);
            if (in_array($method, ['prepare', 'query', 'exec', 'lastinsertid', 'quote'], true)) {
                $usesSqlApi = true;
            }
            if (in_array($method, ['begintransaction', 'commit', 'rollback', 'intransaction', 'transaction'], true)) {
                $usesTransaction = true;
            }
            break;
        }
    }

    $references = [];
    if ($usesPdo) {
        $references[] = 'PDO';
    }
    if ($usesDatabaseManager) {
        $references[] = 'DatabaseManager';
    }
    if ($usesSqlApi && ($usesPdo || $usesSql || $usesDatabaseManager)) {
        $references[] = 'SQL API';
    }
    if ($usesSql) {
        $references[] = 'SQL-команда';
    }
    if ($usesTransaction && ($usesPdo || $usesDatabaseManager)) {
        $references[] = 'ручная транзакция';
    }

    return $references;
}

/** @return list<string> */
function boundaryErrors(ModuleManifest $source, ModuleManifest $target, string $name): array
{
    if ($source->id() === $target->id()) {
        return [];
    }
    $errors = [];
    if (!in_array($target->id(), $source->dependencies(), true)) {
        $errors[] = 'Не объявлена зависимость ' . $target->id();
    }
    if (!in_array($name, $target->exports(), true)) {
        $errors[] = 'Закрытый класс ' . $name;
    }
    return $errors;
}

/** Находит путь возврата от зависимости к источнику, включая косвенные циклы. */
function reaches(array $graph, string $from, string $to, array &$visited): bool
{
    if ($from === $to) {
        return true;
    }
    if (isset($visited[$from])) {
        return false;
    }
    $visited[$from] = true;
    foreach (array_keys($graph[$from] ?? []) as $next) {
        if (reaches($graph, $next, $to, $visited)) {
            return true;
        }
    }
    return false;
}

$registry = ModuleRegistry::boot($root . '/modules');
$modules = $registry->all();
$owners = [];
$files = [];
$graph = [];
foreach ($modules as $id => $manifest) {
    $graph[$id] = [];
    $directory = dirname($manifest->manifestPath());
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        $source = file_get_contents($path);
        check(is_string($source), 'Не прочитан файл модуля: ' . $path);
        $files[$id][$path] = $source;
        // Классы текущей структуры размещены по одному в одноимённых файлах.
        if (preg_match('/\bnamespace\s+(ChurchCMS\\\\Modules\\\\[A-Za-z0-9_\\\\]+)\s*;/i', $source, $match) === 1
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $file->getBasename('.php')) === 1) {
            $namespace = strtolower($match[1]);
            $class = $namespace . '\\' . strtolower($file->getBasename('.php'));
            check(!isset($owners[$class]) || $owners[$class] === $id, 'Неоднозначный владелец класса: ' . $class);
            $owners[$class] = $id;
        }
    }
}

$errors = [];
$legacy = [];
foreach ($modules as $id => $manifest) {
    foreach ($files[$id] ?? [] as $path => $source) {
        $native = nativeStorageReferences($source);
        $adapter = str_ends_with($path, 'Repository.php')
            || str_ends_with($path, 'DatabaseVpdsImportPort.php')
            || str_ends_with($path, 'DocumentStorageFactory.php')
            || str_contains(str_replace('\\', '/', $path), '/migrations/');
        if ($native !== [] && !$adapter) {
            $message = "{$id}: прямой нативный клиент вне адаптера (" . basename($path) . '): ' . implode(', ', $native);
            if ($manifest->hasArchitectureContract()) {
                $errors[] = $message;
            } else {
                $legacy[] = $message;
            }
        }
        foreach (moduleNames($source) as $name) {
            $target = $owners[strtolower($name)] ?? null;
            if ($target === null) {
                // Само объявление namespace не является зависимостью.
                if (preg_match('/\bnamespace\s+' . preg_quote($name, '/') . '\s*;/i', $source) === 1) {
                    continue;
                }
                $message = "{$id}: не разрешено имя {$name} (" . basename($path) . ')';
                if ($manifest->hasArchitectureContract()) {
                    $errors[] = $message;
                } else {
                    $legacy[] = $message;
                }
                continue;
            }
            if ($target === $id) {
                continue;
            }
            $graph[$id][$target] = true;
            foreach (boundaryErrors($manifest, $modules[$target], $name) as $reason) {
                $message = "{$id} → {$target}: {$reason} (" . basename($path) . ')';
                if ($manifest->hasArchitectureContract()) {
                    $errors[] = $message;
                } else {
                    $legacy[] = $message;
                }
            }
        }
    }
}

foreach ($graph as $id => $targets) {
    ksort($targets);
    echo $id . ': ' . implode(', ', array_keys($targets)) . PHP_EOL;
    foreach (array_keys($targets) as $target) {
        $visited = [];
        if (reaches($graph, $target, $id, $visited)) {
            $message = "Циклическая связь {$id} → {$target}";
            if ($modules[$id]->hasArchitectureContract() || $modules[$target]->hasArchitectureContract()) {
                $errors[] = $message;
            } else {
                $legacy[] = $message;
            }
        }
    }
}

foreach (array_unique($legacy) as $message) {
    echo '[Наследие] ' . $message . PHP_EOL;
}
foreach (array_unique($errors) as $message) {
    fwrite(STDERR, '[Ошибка] ' . $message . PHP_EOL);
}
check($errors === [], 'Обнаружены нарушения строгих архитектурных контрактов.');

foreach ($modules as $id => $manifest) {
    foreach ($manifest->exports() as $name) {
        check(($owners[strtolower($name)] ?? null) === $id, "Экспортируемый класс {$name} не принадлежит модулю {$id}.");
    }
}

// Повторная инвентаризация всех PHP-файлов приложения, ядра и модулей.
$storageInventory = [];
$storageInfrastructureFiles = [
    'core/BackupManager.php',
    'core/BackupRestoreOrchestrator.php',
    'core/DatabaseBackend.php',
    'core/DatabaseManager.php',
    'core/DatabaseRestoreManager.php',
    'core/FileRestoreManager.php',
    'core/InstallationHealthCheck.php',
    'core/SqlMigration.php',
    'core/SqlMigrationExecutor.php',
    'core/UpdatePackageApplier.php',
];
$recordStorageDependency = static function (string $path, string $source) use (
    &$storageInventory,
    $root,
    $storageInfrastructureFiles,
): void {
    $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
    $references = storageDependencyReferences($source);
    if ($references === []) {
        return;
    }

    if (str_contains('/' . $relative, '/migrations/')) {
        $category = 'SQL-миграции';
    } elseif (
        str_ends_with($relative, 'Repository.php')
        || $relative === 'modules/migration/DatabaseVpdsImportPort.php'
    ) {
        $category = 'SQL-адаптеры';
    } elseif ($relative === 'modules/documents/DocumentStorageFactory.php') {
        $category = 'Сборка предметных хранилищ';
    } elseif (in_array($relative, $storageInfrastructureFiles, true)) {
        $category = 'SQL-инфраструктура';
    } elseif ($references === ['DatabaseManager']) {
        $category = 'Только DatabaseManager';
    } else {
        $category = 'Прикладной код с PDO/SQL';
    }

    $storageInventory[$category][] = $relative . ': ' . implode(', ', $references);
};

foreach ($files as $moduleFiles) {
    foreach ($moduleFiles as $path => $source) {
        $recordStorageDependency($path, $source);
    }
}
foreach (['app', 'core', 'database/migrations'] as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        $source = file_get_contents($path);
        check(is_string($source), 'Не прочитан файл инвентаризации: ' . $path);
        $recordStorageDependency($path, $source);
    }
}

ksort($storageInventory);
foreach ($storageInventory as $category => $entries) {
    sort($entries, SORT_STRING);
    echo '[Инвентаризация хранилища] ' . $category . ': ' . count($entries) . PHP_EOL;
    foreach ($entries as $entry) {
        echo '  - ' . $entry . PHP_EOL;
    }
}

$organizationBoundaryFiles = [
    $root . '/modules/organizations/OrganizationStore.php',
    $root . '/modules/organizations/OrganizationService.php',
    $root . '/modules/organizations/OrganizationAccessService.php',
];
foreach ($organizationBoundaryFiles as $path) {
    $source = file_get_contents($path);
    check(is_string($source), 'Не прочитан контракт организационного хранилища.');
    check(nativeStorageReferences($source) === [], 'Предметный сервис организаций зависит от нативного клиента: ' . basename($path));
    check(
        preg_match('/->\\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\\s*\\(/i', $source) !== 1,
        'Предметный сервис организаций содержит SQL или ручное управление транзакцией: ' . basename($path),
    );
    check(
        preg_match('/\\b(?:SELECT\\s+|INSERT\\s+INTO|UPDATE\\s+[A-Za-z_]|DELETE\\s+FROM)\\b/i', $source) !== 1,
        'Предметный сервис организаций содержит SQL-команду: ' . basename($path),
    );
}
$organizationRepository = file_get_contents($root . '/modules/organizations/OrganizationRepository.php');
check(
    is_string($organizationRepository) && str_contains($organizationRepository, 'implements OrganizationStore'),
    'SQL-адаптер организаций не реализует предметный контракт.',
);
check(nativeStorageReferences('<?php use PDO; new \Redis();') === ['pdo', 'redis'], 'Не обнаружен нативный клиент.');
check(nativeStorageReferences('<?php use MongoDB\Driver\Manager;') === ['mongodb\driver\manager'], 'Не обнаружен MongoDB.');
check(nativeStorageReferences('<?php // PDO Redis') === [], 'Комментарий принят за нативный клиент.');
$storageReferences = storageDependencyReferences('<?php use PDO; $pdo->prepare("SELECT id FROM records"); $pdo->beginTransaction();');
check(
    in_array('PDO', $storageReferences, true)
        && in_array('SQL API', $storageReferences, true)
        && in_array('SQL-команда', $storageReferences, true)
        && in_array('ручная транзакция', $storageReferences, true),
    'Не обнаружена прямая зависимость от PDO, SQL или ручной транзакции.',
);
check(
    storageDependencyReferences('<?php use ChurchCMS\\Core\\DatabaseManager; DatabaseManager::getInstance();')
        === ['DatabaseManager'],
    'Не выделена ссылка на конкретный DatabaseManager.',
);
check(
    storageDependencyReferences('<?php // PDO SELECT FROM records
$xpath->query("//entry");') === [],
    'Комментарий или обычный XPath query ошибочно принят за SQL-зависимость.',
);

$documentContracts = [
    'DocumentStore.php' => 'interface DocumentStore',
    'DocumentCategoryStore.php' => 'interface DocumentCategoryStore',
    'DocumentFileVersionStore.php' => 'interface DocumentFileVersionStore',
    'DocumentPartnerTombstoneStore.php' => 'interface DocumentPartnerTombstoneStore',
];
foreach ($documentContracts as $file => $declaration) {
    $source = file_get_contents($root . '/modules/documents/' . $file);
    check(
        is_string($source) && str_contains($source, $declaration),
        'Не найден предметный контракт документов: ' . $file,
    );
}

$documentAdapters = [
    'DocumentRepository.php' => 'implements DocumentStore',
    'DocumentCategoryRepository.php' => 'implements DocumentCategoryStore',
    'DocumentFileVersionRepository.php' => 'implements DocumentFileVersionStore',
    'DocumentPartnerTombstoneRepository.php' => 'implements DocumentPartnerTombstoneStore',
];
foreach ($documentAdapters as $file => $declaration) {
    $source = file_get_contents($root . '/modules/documents/' . $file);
    check(
        is_string($source) && str_contains($source, $declaration),
        'SQL-адаптер документов не реализует предметный контракт: ' . $file,
    );
}

$documentBoundaries = [
    'DocumentService.php' => [
        'DocumentStore',
        'OrganizationStore',
        'DocumentCategoryStore',
        'DocumentPartnerTombstoneStore',
    ],
    'DocumentCategoryService.php' => ['DocumentCategoryStore', 'StorageRuntime'],
    'DocumentFileVersionService.php' => [
        'DocumentStore',
        'DocumentFileVersionStore',
        'StorageRuntime',
    ],
    'FederatedDocumentFeedService.php' => ['DocumentStore'],
    'DocumentsAdminController.php' => ['DocumentStorageFactory::runtime()->atomic'],
];
foreach ($documentBoundaries as $file => $contracts) {
    $source = file_get_contents($root . '/modules/documents/' . $file);
    check(is_string($source), 'Не прочитан сценарий документов: ' . $file);
    check(
        storageDependencyReferences($source) === [],
        'Сценарий документов зависит от PDO/DatabaseManager/SQL: ' . $file,
    );
    check(
        preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $source) !== 1,
        'Сценарий документов содержит SQL или ручную транзакцию: ' . $file,
    );
    check(
        preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $source) !== 1,
        'Сценарий документов содержит SQL-команду: ' . $file,
    );
    foreach ($contracts as $contract) {
        check(
            str_contains($source, $contract),
            'Сценарий документов не использует требуемую границу ' . $contract . ': ' . $file,
        );
    }
}

$documentFactory = file_get_contents($root . '/modules/documents/DocumentStorageFactory.php');
check(
    is_string($documentFactory)
        && str_contains($documentFactory, 'DatabaseManager::getInstance()')
        && str_contains($documentFactory, 'StorageRuntime'),
    'Не найден единый составитель предметных хранилищ документов.',
);

$transactionReferences = storageDependencyReferences(
    '<?php use ChurchCMS\\Core\\DatabaseManager; DatabaseManager::getInstance()->transaction(static fn() => null);',
);
check(
    in_array('DatabaseManager', $transactionReferences, true)
        && in_array('ручная транзакция', $transactionReferences, true),
    'Не обнаружена совместимая транзакционная граница DatabaseManager.',
);

$revisionStore = file_get_contents($root . '/core/ContentRevisionStore.php');
check(
    is_string($revisionStore) && str_contains($revisionStore, 'interface ContentRevisionStore'),
    'Не найден предметный контракт истории редакций.',
);
$revisionRepository = file_get_contents($root . '/core/ContentRevisionRepository.php');
check(
    is_string($revisionRepository) && str_contains($revisionRepository, 'implements ContentRevisionStore'),
    'SQL-адаптер истории редакций не реализует предметный контракт.',
);
foreach ([
    $root . '/modules/pages/PageRevisionService.php',
    $root . '/modules/publications/PublicationRevisionService.php',
] as $path) {
    $source = file_get_contents($path);
    check(is_string($source), 'Не прочитан сценарий истории редакций: ' . basename($path));
    check(str_contains($source, 'ContentRevisionStore'), 'Сценарий истории не использует предметный контракт: ' . basename($path));
    check(nativeStorageReferences($source) === [], 'Сценарий истории зависит от нативного клиента: ' . basename($path));
    check(
        preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $source) !== 1,
        'Сценарий истории содержит SQL или ручное управление транзакцией: ' . basename($path),
    );
    check(
        preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $source) !== 1,
        'Сценарий истории содержит SQL-команду: ' . basename($path),
    );
    check(
        preg_match('/\bnew\s+ContentRevisionRepository\s*\(/i', $source) !== 1,
        'Сценарий истории самостоятельно создаёт SQL-адаптер: ' . basename($path),
    );
}


$publicationStore = file_get_contents($root . '/modules/publications/PublicationStore.php');
check(
    is_string($publicationStore) && str_contains($publicationStore, 'interface PublicationStore'),
    'Не найден предметный контракт публикаций.',
);
$publicationTaxonomyStore = file_get_contents($root . '/modules/publications/PublicationTaxonomyStore.php');
check(
    is_string($publicationTaxonomyStore) && str_contains($publicationTaxonomyStore, 'interface PublicationTaxonomyStore'),
    'Не найден предметный контракт категорий и тегов публикаций.',
);
$publicationRepository = file_get_contents($root . '/modules/publications/PublicationRepository.php');
check(
    is_string($publicationRepository) && str_contains($publicationRepository, 'implements PublicationStore'),
    'SQL-адаптер публикаций не реализует предметный контракт.',
);
$publicationTaxonomyRepository = file_get_contents($root . '/modules/publications/PublicationTaxonomyRepository.php');
check(
    is_string($publicationTaxonomyRepository) && str_contains($publicationTaxonomyRepository, 'implements PublicationTaxonomyStore'),
    'SQL-адаптер категорий и тегов не реализует предметный контракт.',
);
foreach ([
    $root . '/modules/publications/PublicationService.php',
    $root . '/modules/publications/PublicationTaxonomyService.php',
] as $path) {
    $source = file_get_contents($path);
    check(is_string($source), 'Не прочитан сценарий публикаций: ' . basename($path));
    check(nativeStorageReferences($source) === [], 'Сценарий публикаций зависит от нативного клиента: ' . basename($path));
    check(
        preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $source) !== 1,
        'Сценарий публикаций содержит SQL или ручное управление транзакцией: ' . basename($path),
    );
    check(
        preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $source) !== 1,
        'Сценарий публикаций содержит SQL-команду: ' . basename($path),
    );
}


$publicSearchStore = file_get_contents($root . '/modules/search/PublicSearchStore.php');
check(
    is_string($publicSearchStore) && str_contains($publicSearchStore, 'interface PublicSearchStore'),
    'Не найден предметный контракт публичного поиска.',
);
$publicSearchRepository = file_get_contents($root . '/modules/search/PublicSearchRepository.php');
check(
    is_string($publicSearchRepository) && str_contains($publicSearchRepository, 'implements PublicSearchStore'),
    'SQL-адаптер публичного поиска не реализует предметный контракт.',
);
$publicSearchService = file_get_contents($root . '/modules/search/PublicSearchService.php');
check(
    is_string($publicSearchService) && str_contains($publicSearchService, 'PublicSearchStore'),
    'Сценарий публичного поиска не использует предметный контракт.',
);
check(nativeStorageReferences($publicSearchService) === [], 'Сценарий публичного поиска зависит от нативного клиента.');
check(
    preg_match('/->\\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\\s*\\(/i', $publicSearchService) !== 1,
    'Сценарий публичного поиска содержит SQL или ручное управление транзакцией.',
);
check(
    preg_match('/\\b(?:SELECT\\s+|INSERT\\s+INTO|UPDATE\\s+[A-Za-z_]|DELETE\\s+FROM)\\b/i', $publicSearchService) !== 1,
    'Сценарий публичного поиска содержит SQL-команду.',
);
check(
    preg_match('/\\bnew\\s+PublicSearchRepository\\s*\\(/i', $publicSearchService) !== 1,
    'Сценарий публичного поиска самостоятельно создаёт SQL-адаптер.',
);

check(
    str_contains($publicationStore, 'findByPublicIdAnySite')
        && str_contains($publicationRepository, 'function findByPublicIdAnySite'),
    'Контракт публикаций не предоставляет поиск по глобальному public_id.',
);

$webhookEndpointStore = file_get_contents($root . '/modules/distribution_webhooks/DistributionWebhookEndpointStore.php');
check(is_string($webhookEndpointStore) && str_contains($webhookEndpointStore, 'interface DistributionWebhookEndpointStore'), 'Не найден контракт адресатов исходящих webhooks.');
$webhookDeliveryStore = file_get_contents($root . '/modules/distribution_webhooks/DistributionWebhookDeliveryStore.php');
check(is_string($webhookDeliveryStore) && str_contains($webhookDeliveryStore, 'interface DistributionWebhookDeliveryStore'), 'Не найден контракт очереди исходящих webhooks.');

$webhookEndpointRepository = file_get_contents($root . '/modules/distribution_webhooks/DistributionWebhookEndpointRepository.php');
check(is_string($webhookEndpointRepository) && str_contains($webhookEndpointRepository, 'implements DistributionWebhookEndpointStore'), 'SQL-адаптер адресатов не реализует предметный контракт.');
$webhookDeliveryRepository = file_get_contents($root . '/modules/distribution_webhooks/DistributionWebhookDeliveryRepository.php');
check(is_string($webhookDeliveryRepository) && str_contains($webhookDeliveryRepository, 'implements DistributionWebhookDeliveryStore'), 'SQL-адаптер очереди не реализует предметный контракт.');

$webhookScenarios = [
    'DistributionWebhookService.php' => ['DistributionWebhookEndpointStore', 'DistributionWebhookDeliveryStore'],
    'DistributionWebhookWorker.php' => ['DistributionWebhookDeliveryStore'],
    'DistributionWebhookAdminController.php' => ['DistributionWebhookEndpointStore', 'DistributionWebhookDeliveryStore'],
    'LazyDistributionWebhookListener.php' => ['PublicationStore'],
];
foreach ($webhookScenarios as $file => $contracts) {
    $source = file_get_contents($root . '/modules/distribution_webhooks/' . $file);
    check(is_string($source), 'Не прочитан сценарий исходящих webhooks: ' . $file);
    foreach ($contracts as $contract) {
        check(str_contains($source, $contract), 'Сценарий не использует предметный контракт ' . $contract . ': ' . $file);
    }
    check(nativeStorageReferences($source) === [], 'Сценарий исходящих webhooks зависит от нативного клиента: ' . $file);
    check(!str_contains($source, 'DatabaseManager'), 'Сценарий исходящих webhooks напрямую открывает БД: ' . $file);
    check(
        preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $source) !== 1,
        'Сценарий исходящих webhooks содержит SQL или ручное управление транзакцией: ' . $file,
    );
    check(
        preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $source) !== 1,
        'Сценарий исходящих webhooks содержит SQL-команду: ' . $file,
    );
    check(
        preg_match('/\bnew\s+DistributionWebhook(?:Endpoint|Delivery)Repository\s*\(/i', $source) !== 1,
        'Сценарий исходящих webhooks самостоятельно создаёт SQL-адаптер: ' . $file,
    );
}

// Общий жизненный цикл миграций не должен знать о PDO и SQL.
$migrationLifecycleFiles = [
    'Migration.php',
    'ReversibleMigration.php',
    'MigrationExecutor.php',
    'MigrationRunner.php',
    'StorageMigrations.php',
];
foreach ($migrationLifecycleFiles as $file) {
    $source = file_get_contents($root . '/core/' . $file);
    check(is_string($source), 'Не прочитан общий контракт миграций: ' . $file);
    check(nativeStorageReferences($source) === [], 'Общий жизненный цикл миграций зависит от нативного клиента: ' . $file);
    check(!str_contains($source, 'DatabaseManager'), 'Общий жизненный цикл миграций напрямую открывает БД: ' . $file);
    check(
        preg_match('/\\b(?:SELECT\\s+|INSERT\\s+INTO|UPDATE\\s+[A-Za-z_]|DELETE\\s+FROM)\\b/i', $source) !== 1,
        'Общий жизненный цикл миграций содержит SQL-команду: ' . $file,
    );
}
$sqlMigration = file_get_contents($root . '/core/SqlMigration.php');
check(
    is_string($sqlMigration) && str_contains($sqlMigration, 'interface SqlMigration')
        && str_contains($sqlMigration, 'PDO'),
    'Не найден отдельный контракт SQL-миграции.',
);
$sqlMigrationExecutor = file_get_contents($root . '/core/SqlMigrationExecutor.php');
check(
    is_string($sqlMigrationExecutor)
        && str_contains($sqlMigrationExecutor, 'implements MigrationExecutor')
        && str_contains($sqlMigrationExecutor, 'DatabaseManager')
        && str_contains($sqlMigrationExecutor, 'PDO'),
    'SQL-исполнитель миграций не изолирован за отдельным адаптером.',
);
$migrationRunner = file_get_contents($root . '/core/MigrationRunner.php');
check(
    is_string($migrationRunner)
        && str_contains($migrationRunner, 'MigrationExecutor')
        && str_contains($migrationRunner, 'executor->migrate')
        && !str_contains($migrationRunner, 'DatabaseManager'),
    'Общий координатор миграций не делегирует выполнение адаптеру.',
);

$adminUserStore = file_get_contents($root . '/core/AdminUserStore.php');
check(
    is_string($adminUserStore)
        && str_contains($adminUserStore, 'interface AdminUserStore')
        && nativeStorageReferences($adminUserStore) === [],
    'Предметный контракт учётной записи администратора зависит от нативного хранилища.',
);
$adminUserRepository = file_get_contents($root . '/core/AdminUserRepository.php');
check(
    is_string($adminUserRepository)
        && str_contains($adminUserRepository, 'implements AdminUserStore')
        && str_contains($adminUserRepository, 'DatabaseManager')
        && str_contains($adminUserRepository, 'PDO'),
    'SQL-адаптер учётных записей не реализует предметный контракт.',
);
$adminAuthService = file_get_contents($root . '/app/services/AdminAuthService.php');
check(
    is_string($adminAuthService)
        && str_contains($adminAuthService, 'AdminUserStore')
        && !str_contains($adminAuthService, 'DatabaseManager')
        && nativeStorageReferences($adminAuthService) === [],
    'Сервис административной аутентификации зависит от нативного хранилища.',
);
check(
    preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $adminAuthService) !== 1
        && preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $adminAuthService) !== 1,
    'Сервис административной аутентификации содержит SQL или ручное управление транзакцией.',
);

$adminAuthorizationStore = file_get_contents($root . '/core/AdminAuthorizationStore.php');
check(
    is_string($adminAuthorizationStore)
        && str_contains($adminAuthorizationStore, 'interface AdminAuthorizationStore')
        && nativeStorageReferences($adminAuthorizationStore) === [],
    'Предметный контракт административных разрешений зависит от нативного хранилища.',
);
$adminAuthorizationRepository = file_get_contents($root . '/core/AdminAuthorizationRepository.php');
check(
    is_string($adminAuthorizationRepository)
        && str_contains($adminAuthorizationRepository, 'implements AdminAuthorizationStore')
        && str_contains($adminAuthorizationRepository, 'DatabaseManager')
        && str_contains($adminAuthorizationRepository, 'PDO'),
    'SQL-адаптер административных разрешений не реализует предметный контракт.',
);
$authorizationService = file_get_contents($root . '/app/services/AuthorizationService.php');
check(
    is_string($authorizationService)
        && str_contains($authorizationService, 'AdminAuthorizationStore')
        && !str_contains($authorizationService, 'DatabaseManager')
        && nativeStorageReferences($authorizationService) === [],
    'Сервис проверки административных разрешений зависит от нативного хранилища.',
);
check(
    preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $authorizationService) !== 1
        && preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $authorizationService) !== 1,
    'Сервис проверки административных разрешений содержит SQL или ручное управление транзакцией.',
);

$adminPasswordResetStore = file_get_contents($root . '/core/AdminPasswordResetStore.php');
check(
    is_string($adminPasswordResetStore)
        && str_contains($adminPasswordResetStore, 'interface AdminPasswordResetStore')
        && nativeStorageReferences($adminPasswordResetStore) === [],
    'Предметный контракт восстановления пароля зависит от нативного хранилища.',
);
$adminPasswordResetRepository = file_get_contents($root . '/core/AdminPasswordResetRepository.php');
check(
    is_string($adminPasswordResetRepository)
        && str_contains($adminPasswordResetRepository, 'implements AdminPasswordResetStore')
        && str_contains($adminPasswordResetRepository, 'DatabaseManager')
        && str_contains($adminPasswordResetRepository, 'PDO'),
    'SQL-адаптер восстановления пароля не реализует предметный контракт.',
);
$adminPasswordResetService = file_get_contents($root . '/app/services/AdminPasswordResetService.php');
check(
    is_string($adminPasswordResetService)
        && str_contains($adminPasswordResetService, 'AdminPasswordResetStore')
        && !str_contains($adminPasswordResetService, 'DatabaseManager')
        && nativeStorageReferences($adminPasswordResetService) === [],
    'Сервис восстановления пароля зависит от нативного хранилища.',
);
check(
    preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $adminPasswordResetService) !== 1
        && preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $adminPasswordResetService) !== 1,
    'Сервис восстановления пароля содержит SQL или ручное управление транзакцией.',
);

$auditLogStore = file_get_contents($root . '/core/AuditLogStore.php');
check(
    is_string($auditLogStore)
        && str_contains($auditLogStore, 'interface AuditLogStore')
        && nativeStorageReferences($auditLogStore) === [],
    'Предметный контракт журнала действий зависит от нативного хранилища.',
);
$auditLogRepository = file_get_contents($root . '/core/AuditLogRepository.php');
check(
    is_string($auditLogRepository)
        && str_contains($auditLogRepository, 'implements AuditLogStore')
        && str_contains($auditLogRepository, 'DatabaseManager')
        && str_contains($auditLogRepository, 'PDO')
        && str_contains($auditLogRepository, 'INSERT INTO audit_events'),
    'SQL-адаптер журнала действий не реализует предметный контракт.',
);
$auditLog = file_get_contents($root . '/core/AuditLog.php');
check(
    is_string($auditLog)
        && str_contains($auditLog, 'AuditLogStore')
        && str_contains($auditLog, 'AuditLogRepository::fromDatabase()')
        && str_contains($auditLog, 'public static function emit(')
        && !str_contains($auditLog, 'DatabaseManager')
        && nativeStorageReferences($auditLog) === [],
    'Фасад журнала действий не использует предметный контракт.',
);
check(
    preg_match('/->\s*(?:prepare|query|exec|beginTransaction|commit|rollBack|inTransaction)\s*\(/i', $auditLog) !== 1
        && preg_match('/\b(?:SELECT\s+|INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM)\b/i', $auditLog) !== 1,
    'Фасад журнала действий содержит SQL или ручное управление транзакцией.',
);

$saints = $modules['saints'];
$organizations = $modules['organizations'];
check(boundaryErrors($saints, $organizations, 'ChurchCMS\\Modules\\Organizations\\OrganizationAccessService') === [], 'Публичный контракт ошибочно запрещён.');
check(boundaryErrors($saints, $organizations, 'ChurchCMS\\Modules\\Organizations\\OrganizationRepository') !== [], 'Прямой доступ к чужому репозиторию ошибочно разрешён.');
check(boundaryErrors($saints, $modules['ministries'], 'ChurchCMS\\Modules\\Ministries\\MinistryService') !== [], 'Необъявленная связь ошибочно разрешена.');
check(moduleNames('<?php // ChurchCMS\\Modules\\Other\\Example') === [], 'Комментарий принят за зависимость.');
check(moduleNames('<?php use ChurchCMS\\Modules\\Organizations\\OrganizationRepository;') === ['ChurchCMS\\Modules\\Organizations\\OrganizationRepository'], 'Не обнаружена запрещённая ссылка.');
$visited = [];
check(reaches(['aa' => ['bb' => true], 'bb' => ['cc' => true]], 'aa', 'cc', $visited), 'Не обнаружена косвенная связь.');

$fixture = sys_get_temp_dir() . '/churchcms-module-graph-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700);
try {
    foreach (['aa', 'bb'] as $id) {
        mkdir($fixture . '/' . $id, 0700);
    }
    $write = static function (string $id, array $dependencies) use ($fixture): void {
        file_put_contents($fixture . '/' . $id . '/module.json', json_encode([
            'id' => $id,
            'version' => '1.0.0',
            'architecture' => 1,
            'disableable' => true,
            'dependencies' => $dependencies,
            'routes' => [],
            'capabilities' => [],
        ], JSON_THROW_ON_ERROR));
    };
    $write('aa', ['bb']);
    $write('bb', ['aa']);
    rejects(fn() => ModuleRegistry::boot($fixture), 'Циклический манифест ошибочно принят.');
    $write('bb', ['missing']);
    rejects(fn() => ModuleRegistry::boot($fixture), 'Неизвестная зависимость ошибочно принята.');
    $write('bb', []);
    $test = ModuleRegistry::boot($fixture);
    check(array_keys($test->ordered()) === ['bb', 'aa'], 'Неверный порядок зависимостей.');
    rejects(fn() => $test->active(['bb']), 'Разрешено отключение обязательной зависимости.');
    check(array_keys($test->active(['aa'])) === ['bb'], 'Не отключён зависимый модуль.');
} finally {
    foreach (['aa', 'bb'] as $id) {
        unlink($fixture . '/' . $id . '/module.json');
        rmdir($fixture . '/' . $id);
    }
    rmdir($fixture);
}

$router = new Router();
$router->registerControllerFactory(stdClass::class, static fn(): stdClass => new stdClass());
check($router->createController(stdClass::class) !== $router->createController(stdClass::class), 'Контроллер ошибочно разделяется между вызовами.');
$router->add('POST', '/admin/saints', [stdClass::class, 'example'], [], 'admin_saints_create');
rejects(fn() => $router->validateModuleRoutes($saints, 0), 'Незащищённый административный маршрут принят.');
echo "Проверка архитектурных контрактов завершена. Модулей: " . count($modules) . "; замечаний наследия: " . count(array_unique($legacy)) . PHP_EOL;
