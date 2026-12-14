<?php

declare(strict_types=1);

namespace ChurchCMS\Core;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/** Внедряемые часы для моментов времени; хранение в UTC. */
final readonly class Clock
{
    public function __construct(private ?Closure $source = null)
    {
    }

    public function now(): DateTimeImmutable
    {
        $instant = $this->source === null ? new DateTimeImmutable('now') : ($this->source)();
        if (!$instant instanceof DateTimeImmutable) {
            throw new LogicException('Часы должны возвращать DateTimeImmutable.');
        }
        return $instant->setTimezone(new DateTimeZone('UTC'));
    }

    public function sqlTimestamp(): string
    {
        return $this->now()->format('Y-m-d H:i:s');
    }
}
