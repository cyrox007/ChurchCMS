<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Media;

use ChurchCMS\Core\Config;
use RuntimeException;

/**
 * Связывает проверенные байты медиа с конкретным логическим снимком БД.
 * Не изменяет реестр архива и не заполняет рабочий кэш при резервировании.
 */
final class MediaBackupSnapshot
{
    /** @return array{0:array,1:list<array>} */
    public static function capture(string $snapshot, array $database, ?MediaArchiveBackend $archive = null): array
    {
        $references = self::references($snapshot, $database);
        $root = (string) Config::get('media.storage_path', '');
        $storage = MediaBlobStorage::fromConfig();
        self::assertSeparateRoots($root, $snapshot);

        $locations = [];
        foreach (self::rows($snapshot, $database, 'media_archive_locations', ['sha256', 'bytes', 'state', 'backend', 'object_key']) as $row) {
            if ($row['state'] === 'ready') {
                $locations[$row['sha256']] = $row;
            }
        }

        $files = [];
        $archived = 0;
        foreach ($references as $sha => $bytes) {
            $relative = 'media/' . MediaBlobStorage::relativePathForHash($sha);
            $target = $snapshot . '/' . $relative;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
                throw new RuntimeException('Не удалось создать каталог копии медиа.');
            }

            $source = is_dir($root) ? $storage->readablePath($sha, $bytes) : null;
            if ($source !== null) {
                if (!copy($source, $target)) {
                    throw new RuntimeException('Не удалось скопировать медиа: ' . $sha);
                }
            } else {
                $location = $locations[$sha] ?? null;
                if ($location === null || (string) $bytes !== $location['bytes']) {
                    throw new RuntimeException('Отсутствует обязательный медиафайл: ' . $sha);
                }
                $archive ??= MediaArchiveBackendFactory::fromConfig();
                if ($archive === null || $archive->id() !== $location['backend']
                    || $location['object_key'] !== MediaBlobStorage::relativePathForHash($sha)) {
                    throw new RuntimeException('Архив обязательного медиафайла недоступен: ' . $sha);
                }
                MediaArchiveService::fetchVerified($archive, $location['object_key'], $target, $sha, $bytes);
                $archived++;
            }

            @chmod($target, 0600);
            clearstatcache(true, $target);
            if (is_link($target) || filesize($target) !== $bytes || hash_file('sha256', $target) !== $sha) {
                throw new RuntimeException('Не совпадает размер или SHA-256 медиа: ' . $sha);
            }
            $files[] = ['path' => $relative, 'bytes' => $bytes, 'sha256' => $sha];
        }

        $local = MediaStorageReportService::scanLocal($root, $references);
        return [[
            'storage_path' => $root,
            'required_count' => count($references),
            'archived_count' => $archived,
            'missing_count' => 0,
            'orphan_count' => $local['orphan_count'],
            'orphan_bytes' => $local['orphan_bytes'],
        ], $files];
    }

    /** Проверяет полноту по снимку БД, а не только по списку файлов манифеста. */
    public static function verify(string $snapshot, array $manifest): void
    {
        $references = self::references($snapshot, $manifest['database']);
        $entries = [];
        foreach ($manifest['files'] as $entry) {
            if (!str_starts_with($entry['path'], 'media/')) {
                continue;
            }
            $sha = $entry['sha256'];
            if (isset($entries[$sha]) || !isset($references[$sha])
                || $entry['bytes'] !== $references[$sha]
                || $entry['path'] !== 'media/' . MediaBlobStorage::relativePathForHash($sha)) {
                throw new RuntimeException('Некорректная запись медиа в резервной копии.');
            }
            $entries[$sha] = true;
        }

        $media = $manifest['media'] ?? null;
        if ($media === null && $references === [] && $entries === []) {
            // Старый формат без медиаданных остаётся читаемым.
            return;
        }
        if (!is_array($media) || !is_string($media['storage_path'] ?? null)
            || $media['storage_path'] === ''
            || ($media['required_count'] ?? null) !== count($references)
            || ($media['missing_count'] ?? null) !== 0
            || count($entries) !== count($references)) {
            throw new RuntimeException('Резервная копия не содержит полного набора медиа из снимка БД.');
        }
    }

    /** Восстанавливает неизменяемые SHA-объекты; посторонние файлы не удаляются. */
    public static function restore(string $snapshot, array $manifest): int
    {
        $media = $manifest['media'] ?? null;
        if ($media === null) {
            return 0;
        }
        $root = (string) Config::get('media.storage_path', '');
        if ($root !== $media['storage_path']) {
            throw new RuntimeException('Путь медиахранилища отличается от снимка. Настройте изолированный стенд с тем же путём.');
        }
        self::assertSeparateRoots($root, $snapshot);
        $storage = MediaBlobStorage::fromConfig();
        $count = 0;
        foreach ($manifest['files'] as $entry) {
            if (str_starts_with($entry['path'], 'media/')) {
                $storage->restoreBlob($snapshot . '/' . $entry['path'], $entry['sha256'], $entry['bytes']);
                $count++;
            }
        }
        return $count;
    }

    /** @return array<string,int> */
    private static function references(string $snapshot, array $database): array
    {
        $references = [];
        foreach (['media_assets', 'media_derivatives'] as $table) {
            foreach (self::rows($snapshot, $database, $table, ['sha256', 'bytes']) as $row) {
                $sha = $row['sha256'];
                $bytes = (int) $row['bytes'];
                if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1
                    || $bytes <= 0 || (string) $bytes !== $row['bytes']
                    || (isset($references[$sha]) && $references[$sha] !== $bytes)) {
                    throw new RuntimeException('Некорректная ссылка на медиа в снимке БД.');
                }
                $references[$sha] = $bytes;
            }
        }
        return $references;
    }

    /** Читает только нужные столбцы существующего формата base64-or-null. */
    private static function rows(string $snapshot, array $database, string $table, array $fields): iterable
    {
        foreach ($database['tables'] as $entry) {
            if ($entry['name'] !== $table) {
                continue;
            }
            if ($entry['path'] !== 'database/' . $table . '.ndjson' || ($database['encoding'] ?? null) !== 'base64-or-null') {
                throw new RuntimeException('Неизвестный формат снимка медиатаблицы.');
            }
            $indices = [];
            foreach ($fields as $field) {
                $index = array_search($field, $entry['columns'], true);
                if ($index === false) {
                    throw new RuntimeException('В снимке медиатаблицы отсутствует столбец: ' . $field);
                }
                $indices[$field] = $index;
            }
            $file = new \SplFileObject($snapshot . '/' . $entry['path'], 'rb');
            $count = 0;
            while (!$file->eof()) {
                $line = $file->fgets();
                if ($line === '' && $file->eof()) {
                    break;
                }
                $values = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                $row = [];
                foreach ($indices as $field => $index) {
                    $value = $values[$index] ?? null;
                    $decoded = is_string($value) ? base64_decode($value, true) : false;
                    if ($decoded === false) {
                        throw new RuntimeException('Повреждённое значение медиатаблицы в снимке.');
                    }
                    $row[$field] = $decoded;
                }
                $count++;
                yield $row;
            }
            if ($count !== $entry['rows']) {
                throw new RuntimeException('Число строк медиатаблицы не совпадает с манифестом.');
            }
            return;
        }
    }

    private static function assertSeparateRoots(string $root, string $snapshot): void
    {
        $media = realpath($root);
        $backup = realpath($snapshot);
        if ($backup === false || is_link($root)) {
            throw new RuntimeException('Небезопасный путь медиахранилища или снимка.');
        }
        if ($media !== false) {
            $media = rtrim($media, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $backup = rtrim($backup, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (DIRECTORY_SEPARATOR === '\\') {
                $media = strtolower($media);
                $backup = strtolower($backup);
            }
            if (str_starts_with($media, $backup) || str_starts_with($backup, $media)) {
                throw new RuntimeException('Медиахранилище и резервная копия не должны пересекаться.');
            }
        }
    }
}
