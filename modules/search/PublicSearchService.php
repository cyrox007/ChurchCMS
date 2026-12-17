<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Search;

use ChurchCMS\Core\DatabaseManager;
use InvalidArgumentException;

final class PublicSearchService
{
    private const QUERY_MIN = 2;
    private const QUERY_MAX = 120;
    private const TYPE_LIMIT = 20;
    private const TOTAL_LIMIT = 50;

    public function __construct(private readonly PublicSearchStore $store)
    {
    }

    public static function fromDatabase(): self
    {
        return new self(
            PublicSearchRepository::fromDatabase(),
        );
    }

    /**
     * @return array{
     *   query:string,
     *   items:list<array{
     *     type:string,
     *     title:string,
     *     excerpt:string,
     *     url:string,
     *     score:int
     *   }>
     * }
     */
    public function search(
        string $query,
        string $siteKey = 'default',
    ): array {
        $query = self::query($query);
        $pattern = '%' . self::escapeLike($query) . '%';

        $items = array_merge(
            $this->publications($pattern, $siteKey),
            $this->pages($pattern, $siteKey),
            $this->documents($pattern, $siteKey),
            $this->people($pattern, $siteKey),
            $this->events($pattern, $siteKey),
            $this->educationPrograms($pattern, $siteKey),
        );

        foreach ($items as &$item) {
            $item['score'] = self::score(
                $query,
                (string) $item['title'],
            );
        }
        unset($item);

        usort(
            $items,
            static function (array $left, array $right): int {
                $score = $right['score'] <=> $left['score'];
                if ($score !== 0) {
                    return $score;
                }

                $type = strcmp(
                    (string) $left['type'],
                    (string) $right['type'],
                );
                if ($type !== 0) {
                    return $type;
                }

                return strcasecmp(
                    (string) $left['title'],
                    (string) $right['title'],
                );
            },
        );

        return [
            'query' => $query,
            'items' => array_slice(
                $items,
                0,
                self::TOTAL_LIMIT,
            ),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function publications(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'publication',
                'title' => (string) $row['title'],
                'excerpt' => (string) ($row['excerpt'] ?? ''),
                'url' => '/publications/' . rawurlencode((string) $row['slug']),
            ],
            $this->store->publications($pattern, $siteKey, gmdate('Y-m-d H:i:s')),
        );
    }

    private function pages(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'page',
                'title' => (string) $row['title'],
                'excerpt' => self::excerpt((string) ($row['body_html'] ?? '')),
                'url' => '/pages/' . ltrim((string) $row['path'], '/'),
            ],
            $this->store->pages($pattern, $siteKey, gmdate('Y-m-d H:i:s')),
        );
    }

    private function documents(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'document',
                'title' => (string) $row['title'],
                'excerpt' => (string) ($row['summary'] ?? ''),
                'url' => '/documents/' . rawurlencode((string) $row['public_id']),
            ],
            $this->store->documents($pattern, $siteKey),
        );
    }

    private function people(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'person',
                'title' => (string) $row['display_name'],
                'excerpt' => self::excerpt((string) ($row['biography_html'] ?? '')),
                'url' => '/people/' . rawurlencode((string) $row['public_id']),
            ],
            $this->store->people($pattern, $siteKey),
        );
    }

    private function events(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'event',
                'title' => (string) $row['title'],
                'excerpt' => (string) ($row['excerpt'] ?? ''),
                'url' => '/events/' . rawurlencode((string) $row['public_id']),
            ],
            $this->store->events($pattern, $siteKey),
        );
    }

    private function educationPrograms(string $pattern, string $siteKey): array
    {
        return array_map(
            static fn(array $row): array => [
                'type' => 'education_program',
                'title' => (string) $row['title'],
                'excerpt' => (string) ($row['summary'] ?? ''),
                'url' => '/education/programs/' . rawurlencode((string) $row['public_id']),
            ],
            $this->store->educationPrograms($pattern, $siteKey),
        );
    }

    private static function query(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', trim($value));
        $value = is_string($value) ? $value : '';
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : strlen($value);

        if ($length < self::QUERY_MIN || $length > self::QUERY_MAX) {
            throw new InvalidArgumentException(
                'Поисковый запрос должен содержать от 2 до 120 символов.'
            );
        }

        return $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private static function score(string $query, string $title): int
    {
        $query = self::lower($query);
        $title = self::lower(trim($title));

        if ($title === $query) {
            return 300;
        }

        if (str_starts_with($title, $query)) {
            return 200;
        }

        if (str_contains($title, $query)) {
            return 100;
        }

        return 10;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);
    }

    private static function excerpt(string $value): string
    {
        $value = trim(strip_tags($value));
        $value = preg_replace('/\s+/u', ' ', $value);
        $value = is_string($value) ? $value : '';

        if ($value === '') {
            return '';
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, 240, 'UTF-8')
            : substr($value, 0, 240);
    }
}
