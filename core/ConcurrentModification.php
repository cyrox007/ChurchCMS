<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

final class ConcurrentModification extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Запись уже изменена другим пользователем. Обновите страницу.');
    }

    /** Версия формы обязательна; отсутствие не разрешает слепую запись. */
    public static function submitted(mixed $value, int $current): int
    {
        $version = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($version === false || $version !== $current) {
            throw new self();
        }
        return $version;
    }
}
