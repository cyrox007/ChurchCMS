<?php

declare(strict_types=1);

use ChurchCMS\Core\BackupManager;
use ChurchCMS\Core\Config;
use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\DatabaseRestoreManager;
use ChurchCMS\Core\FileRestoreManager;
use ChurchCMS\Core\ModuleRuntimeLoader;
use ChurchCMS\Modules\Media\MediaArchiveBackend;
use ChurchCMS\Modules\Media\MediaArchiveRepository;
use ChurchCMS\Modules\Media\MediaArchiveService;
use ChurchCMS\Modules\Media\MediaBlobStorage;
use ChurchCMS\Modules\Media\MediaPublicFileService;
use ChurchCMS\Modules\Media\MediaRepository;
use ChurchCMS\Modules\Media\MediaService;
use ChurchCMS\Modules\Media\MediaUploadService;
use ChurchCMS\Modules\Organizations\OrganizationService;

require dirname(__DIR__) . '/core.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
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

$work = sys_get_temp_dir() . '/churchcms-media-backup-' . bin2hex(random_bytes(6));
check(mkdir($work, 0700), 'Не создан тестовый каталог.');
$backupRoot = $work . '/backups';
$root = dirname(__DIR__);
$db = DatabaseManager::getInstance();
$storage = MediaBlobStorage::fromConfig();
$media = MediaService::fromDatabase();
$archive = new class implements MediaArchiveBackend {
    public array $objects = [];
    public bool $unavailable = false;

    public function id(): string { return 'test-archive'; }

    public function put(string $sourcePath, string $objectKey, string $sha256, int $bytes, string $mimeType): void
    {
        $this->objects[$objectKey] = file_get_contents($sourcePath);
    }

    public function fetch(string $objectKey, string $targetPath): void
    {
        if ($this->unavailable || !isset($this->objects[$objectKey])) {
            throw new RuntimeException('Тестовый архив недоступен.');
        }
        file_put_contents($targetPath, $this->objects[$objectKey]);
    }

    public function metadata(string $objectKey): ?array
    {
        $value = $this->objects[$objectKey] ?? null;
        return $value === null ? null : ['bytes' => strlen($value), 'sha256' => hash('sha256', $value)];
    }

    public function delete(string $objectKey): void { unset($this->objects[$objectKey]); }
};

$manager = new BackupManager($db, $root, $backupRoot, $archive);
$organization = OrganizationService::fromDatabase()->ensureSiteRoot('Тест резервирования медиа', 'parish');
$image = imagecreatetruecolor(160, 120);
imagefilledrectangle($image, 0, 0, 159, 119, imagecolorallocate($image, 60, 90, 120));
check(imagepng($image, $work . '/photo.png'), 'Не создано изображение.');
file_put_contents($work . '/document.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
// Синтетический MP4 с распознаваемым контейнером, без реальных кадров.
file_put_contents($work . '/video.mp4', hex2bin('00000018667479706d703432000000006d70343269736f6d'));

$assets = [];
foreach (['photo.png', 'document.pdf', 'video.mp4'] as $name) {
    $id = MediaUploadService::fromConfig()->importFile($work . '/' . $name, $name, $organization->publicId);
    $media->setVisibility($id, 'public');
    $asset = MediaRepository::fromDatabase()->findByPublicId($id);
    check($asset !== null, 'Не найдена карточка медиа.');
    $assets[$name] = $asset;
}
$photo = $assets['photo.png'];
$document = $assets['document.pdf'];
$video = $assets['video.mp4'];
$derivative = ModuleRuntimeLoader::capability('media', 'media.derivatives')->generate($photo->publicId, 'thumbnail');
$archiveService = new MediaArchiveService($storage, MediaArchiveRepository::fromDatabase(), $archive);
$archiveService->archive($document->sha256, $document->bytes, $document->mimeType, true);
check(!is_file($storage->pathForHash($document->sha256)), 'Архивная копия должна отсутствовать локально.');

$orphanBytes = 'непривязанный тестовый файл';
$orphanSha = hash('sha256', $orphanBytes);
file_put_contents($work . '/orphan', $orphanBytes);
$storage->restoreBlob($work . '/orphan', $orphanSha, strlen($orphanBytes));

$archive->unavailable = true;
rejects(fn() => $manager->create(), 'Недоступный архив ошибочно принят.');
$archive->unavailable = false;
$objectKey = MediaBlobStorage::relativePathForHash($document->sha256);
$archiveObject = $archive->objects[$objectKey];
$archive->objects[$objectKey] = str_repeat('x', strlen($archiveObject));
rejects(fn() => $manager->create(), 'Повреждённый архив ошибочно принят.');
$archive->objects[$objectKey] = $archiveObject;

$videoPath = $storage->pathForHash($video->sha256);
unlink($videoPath);
rejects(fn() => $manager->create(), 'Отсутствующий оригинал ошибочно принят.');
$storage->restoreBlob($work . '/video.mp4', $video->sha256, $video->bytes);
check($manager->backups() === [], 'Неполная копия опубликована.');

$id = $manager->create()['id'];
check($manager->verify($id), 'Проверка резервной копии не пройдена.');
$manifestPath = $backupRoot . '/' . $id . '/manifest.json';
$manifestJson = file_get_contents($manifestPath);
$manifest = json_decode($manifestJson, true, 64, JSON_THROW_ON_ERROR);
check($manifest['database']['driver'] === $db->backend()->value, 'Манифест потерял тип основной СУБД.');
check(is_string($manifest['database']['server_version'] ?? null) && $manifest['database']['server_version'] !== '', 'Манифест не содержит версию сервера.');
check($manifest['media']['required_count'] >= 4, 'Не включены оригиналы и производные.');
check($manifest['media']['archived_count'] === 1, 'Архивный оригинал не включён в снимок.');
check($manifest['media']['orphan_count'] >= 1, 'Не учтён осиротевший файл.');
check(!is_file($storage->pathForHash($document->sha256)), 'Резервирование изменило рабочий кэш.');

$foreignManifest = $manifest;
$foreignManifest['database']['driver'] = $db->backend()->value === 'mysql' ? 'mariadb' : 'mysql';
file_put_contents($manifestPath, json_encode($foreignManifest, JSON_THROW_ON_ERROR));
rejects(fn() => (new DatabaseRestoreManager($db, $root, $backupRoot))->restore($id), 'Разрешено восстановление из другого типа СУБД.');
rejects(fn() => (new FileRestoreManager($db, $root, $backupRoot))->restore($id), 'Разрешена замена конфигурации другим типом СУБД.');
file_put_contents($manifestPath, $manifestJson);

$blobPath = $backupRoot . '/' . $id . '/media/' . MediaBlobStorage::relativePathForHash($photo->sha256);
$blob = file_get_contents($blobPath);
file_put_contents($blobPath, str_repeat('x', strlen($blob)));
rejects(fn() => $manager->verify($id), 'Повреждённый файл резервной копии принят.');
file_put_contents($blobPath, $blob);
$manifest['files'] = array_values(array_filter($manifest['files'], fn(array $entry): bool => $entry['sha256'] !== $photo->sha256));
file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
rejects(fn() => $manager->verify($id), 'Неполный список медиа ошибочно принят.');
file_put_contents($manifestPath, $manifestJson);

// Удаляем зарегистрированные файлы и записи только из одноразовой тестовой установки.
$manifest = json_decode($manifestJson, true, 64, JSON_THROW_ON_ERROR);
foreach ($manifest['files'] as $entry) {
    if (str_starts_with($entry['path'], 'media/')) {
        $path = $storage->pathForHash($entry['sha256']);
        if (is_file($path)) {
            unlink($path);
        }
    }
}
$db->connection()->exec('DELETE FROM media_derivatives');
$db->connection()->exec('DELETE FROM media_assets');
$db->connection()->exec('DELETE FROM media_archive_locations');
$archive->unavailable = true;

// Восстановление не зависит от доступности исходного архивного транспорта.
(new FileRestoreManager($db, $root, $backupRoot))->restore($id);
(new DatabaseRestoreManager($db, $root, $backupRoot))->restore($id);
$public = MediaPublicFileService::fromConfig();
foreach ($assets as $asset) {
    $resolved = $public->resolve($asset->publicId, $asset->sha256, 'original');
    check($resolved !== null && hash_file('sha256', $resolved->path) === $asset->sha256, 'Не восстановлен публичный оригинал.');
    check($public::url($asset->publicId, $asset->sha256, 'original') === '/media/' . $asset->publicId . '/' . $asset->sha256 . '/original', 'Изменился публичный URL.');
}
$resolved = $public->resolve($photo->publicId, $derivative->sha256, 'thumbnail');
check($resolved !== null && hash_file('sha256', $resolved->path) === $derivative->sha256, 'Не восстановлена производная.');
check(is_file($storage->pathForHash($orphanSha)), 'Удалён посторонний файл медиахранилища.');
echo "Резервирование и восстановление медиа проверены.\n";
