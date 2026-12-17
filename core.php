<?php

declare(strict_types=1);

require_once __DIR__ . '/core/PlatformRequirements.php';
\ChurchCMS\Core\PlatformRequirements::enforce();

define('CHURCHCMS_ROOT', __DIR__);

$autoloader = CHURCHCMS_ROOT . '/core/RuntimeAutoloader.php';
if (!is_file($autoloader)) {
    throw new RuntimeException('ChurchCMS runtime autoloader is missing.');
}
require_once $autoloader;

\ChurchCMS\Core\RuntimeAutoloader::register(CHURCHCMS_ROOT);

$required = [
    '/core/Config.php',
    '/core/SessionSecurity.php',
    '/core/Csrf.php',
    '/core/SecurityHeaders.php',
    '/core/SecretVault.php',
    '/core/PageCache.php',
    '/core/PublicFormToken.php',
    '/core/SeoRenderer.php',
    '/core/ShareLinks.php',
    '/core/Request.php',
    '/core/Response.php',
    '/core/RouteTemplate.php',
    '/core/Router.php',
    '/core/DatabaseManager.php',
    '/core/Migration.php',
    '/core/MigrationRunner.php',
    '/core/ApiResponse.php',
    '/core/ApiAccess.php',
    '/core/ApiResource.php',
    '/core/ApiTokenAuthenticator.php',
    '/core/RateLimiter.php',
    '/core/SyndicationEntry.php',
    '/core/SyndicationProvider.php',
    '/core/TargetAwareSyndicationProvider.php',
    '/core/SyndicationRegistry.php',
    '/core/SyndicationFeed.php',
    '/core/SyndicationRenderer.php',
    '/core/Rss2SyndicationRenderer.php',
    '/core/RamblerSyndicationRenderer.php',
    '/core/Smi2SyndicationRenderer.php',
    '/core/ModuleManifest.php',
    '/core/ModuleRegistry.php',
    '/core/ModuleRuntimeProvider.php',
    '/core/ModuleRuntimeLoader.php',
];

foreach ($required as $file) {
    $path = CHURCHCMS_ROOT . $file;
    if (!is_file($path)) {
        throw new RuntimeException("Required core file is missing: {$file}");
    }
    require_once $path;
}

\ChurchCMS\Core\Config::load(CHURCHCMS_ROOT . '/config/app.php');

$script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
$installer = realpath(CHURCHCMS_ROOT . '/install.php');
if (
    session_status() === PHP_SESSION_ACTIVE
    && $script !== false
    && $installer !== false
    && $script === $installer
) {
    // Мастер установки открывает собственную сессию для CSRF до загрузки ядра.
    // Сохраняем её перед настройкой runtime-сессии, не меняя общий контракт безопасности.
    session_write_close();
}

\ChurchCMS\Core\SessionSecurity::configure();

$registry = \ChurchCMS\Core\ModuleRegistry::boot(CHURCHCMS_ROOT . '/modules');
\ChurchCMS\Core\ModuleRuntimeLoader::boot($registry);

require CHURCHCMS_ROOT . '/config/routes.php';
