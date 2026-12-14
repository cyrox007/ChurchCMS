<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use RuntimeException;

final class ModuleManifest
{
    private function __construct(
        private readonly string $path,
        private readonly array $data,
    ) {
    }

    public static function load(string $path): self
    {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Module manifest is missing or unsafe.');
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read module manifest.');
        }

        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid module manifest.');
        }

        $id = $data['id'] ?? '';
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9_.-]{1,63}$/D', $id) !== 1) {
            throw new RuntimeException('Invalid module id.');
        }

        $entrypoint = $data['runtime'] ?? null;
        if ($entrypoint !== null && (!is_string($entrypoint) || $entrypoint === '' || str_contains($entrypoint, '..') || str_starts_with($entrypoint, '/'))) {
            throw new RuntimeException("Invalid runtime entrypoint for module {$id}.");
        }

        $manifest = new self($path, $data);
        $manifest->validateArchitecture();
        return $manifest;
    }

    public function id(): string
    {
        return (string) $this->data['id'];
    }

    public function name(): string
    {
        return (string) ($this->data['name'] ?? $this->id());
    }

    public function runtimeEntrypoint(): ?string
    {
        $value = $this->data['runtime'] ?? null;
        return is_string($value) ? $value : null;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        $items = $this->data['capabilities'] ?? [];
        return is_array($items) ? array_values(array_filter($items, 'is_string')) : [];
    }

    /** Явный контракт вводится постепенно, без изменения старых модулей. */
    public function hasArchitectureContract(): bool
    {
        return ($this->data['architecture'] ?? null) === 1;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return $this->data['dependencies'] ?? [];
    }

    /** @return list<string> Полные имена публичных классов. */
    public function exports(): array
    {
        return $this->data['exports'] ?? [];
    }

    /** @return array<string,string|null> Имена маршрутов и требуемые права. */
    public function routes(): array
    {
        return $this->data['routes'] ?? [];
    }

    public function disableable(): bool
    {
        return $this->hasArchitectureContract() && ($this->data['disableable'] ?? false) === true;
    }

    private function validateArchitecture(): void
    {
        $id = $this->id();
        foreach (['dependencies', 'exports', 'permissions'] as $field) {
            $values = $this->data[$field] ?? [];
            if (!is_array($values) || !array_is_list($values)) {
                throw new RuntimeException("Некорректное поле {$field} модуля {$id}.");
            }
            foreach ($values as $value) {
                if (!is_string($value) || trim($value) === '') {
                    throw new RuntimeException("Некорректное значение {$field} модуля {$id}.");
                }
            }
            if (count(array_unique($values)) !== count($values)) {
                throw new RuntimeException("Повтор значения {$field} модуля {$id}.");
            }
        }

        if (!$this->hasArchitectureContract()) {
            if (array_key_exists('architecture', $this->data)) {
                throw new RuntimeException("Неизвестный архитектурный контракт модуля {$id}.");
            }
            return;
        }

        if (!is_string($this->data['version'] ?? null)
            || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9.-]+)?$/D', $this->data['version']) !== 1
            || !is_bool($this->data['disableable'] ?? null)
            || !is_array($this->data['routes'] ?? null)
            || !is_array($this->data['capabilities'] ?? null)
            || !array_is_list($this->data['capabilities'])
            || $this->capabilities() !== $this->data['capabilities']
        ) {
            throw new RuntimeException("Неполный архитектурный контракт модуля {$id}.");
        }
        foreach ($this->routes() as $name => $permission) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]+$/D', $name) !== 1
                || ($permission !== null && !in_array($permission, $this->data['permissions'] ?? [], true))) {
                throw new RuntimeException("Некорректный маршрут или право модуля {$id}.");
            }
        }
    }

    public function manifestPath(): string
    {
        return $this->path;
    }
}
