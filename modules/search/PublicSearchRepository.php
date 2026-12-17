<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Search;

use ChurchCMS\Core\DatabaseManager;
use PDO;

final class PublicSearchRepository implements PublicSearchStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromDatabase(): self
    {
        return new self(DatabaseManager::getInstance()->connection());
    }

    public function publications(string $pattern, string $siteKey, string $now): array
    {
        return $this->rows(
            "SELECT title, excerpt, slug
             FROM publications
             WHERE site_key = :site_key
               AND status = 'published'
               AND published_at IS NOT NULL
               AND published_at <= :now
               AND (
                   LOWER(title) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(slug) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(excerpt) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY published_at DESC, id DESC
             LIMIT 20",
            ['site_key' => $siteKey, 'now' => $now, 'pattern' => $pattern],
        );
    }

    public function pages(string $pattern, string $siteKey, string $now): array
    {
        return $this->rows(
            "SELECT title, path, body_html
             FROM pages
             WHERE site_key = :site_key
               AND status = 'published'
               AND published_at IS NOT NULL
               AND published_at <= :now
               AND (
                   LOWER(title) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(path) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(body_html) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY updated_at DESC, id DESC
             LIMIT 20",
            ['site_key' => $siteKey, 'now' => $now, 'pattern' => $pattern],
        );
    }

    public function documents(string $pattern, string $siteKey): array
    {
        return $this->rows(
            "SELECT public_id, title, summary, document_number
             FROM documents
             WHERE site_key = :site_key
               AND status = 'published'
               AND visibility = 'public'
               AND (
                   LOWER(title) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(summary) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(document_number) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY updated_at DESC, id DESC
             LIMIT 20",
            ['site_key' => $siteKey, 'pattern' => $pattern],
        );
    }

    public function people(string $pattern, string $siteKey): array
    {
        return $this->rows(
            "SELECT public_id, display_name, first_name, middle_name,
                    last_name, biography_html
             FROM people
             WHERE site_key = :site_key
               AND status = 'active'
               AND (
                   LOWER(display_name) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(first_name) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(middle_name) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(last_name) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(biography_html) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY display_name ASC, id ASC
             LIMIT 20",
            ['site_key' => $siteKey, 'pattern' => $pattern],
        );
    }

    public function events(string $pattern, string $siteKey): array
    {
        return $this->rows(
            "SELECT public_id, title, excerpt, location_name
             FROM events
             WHERE site_key = :site_key
               AND status = 'published'
               AND (
                   LOWER(title) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(excerpt) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(location_name) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY starts_at DESC, id DESC
             LIMIT 20",
            ['site_key' => $siteKey, 'pattern' => $pattern],
        );
    }

    public function educationPrograms(string $pattern, string $siteKey): array
    {
        return $this->rows(
            "SELECT public_id, title, summary, education_level,
                    study_form, qualification
             FROM education_programs
             WHERE site_key = :site_key
               AND status = 'published'
               AND (
                   LOWER(title) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(summary) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(education_level) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(study_form) LIKE LOWER(:pattern) ESCAPE '!'
                   OR LOWER(qualification) LIKE LOWER(:pattern) ESCAPE '!'
               )
             ORDER BY sort_order ASC, title ASC, id ASC
             LIMIT 20",
            ['site_key' => $siteKey, 'pattern' => $pattern],
        );
    }

    /** @param array<string,string> $parameters @return list<array<string,mixed>> */
    private function rows(string $sql, array $parameters): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }
}
