<?php

namespace App\Domain\Controls;

/** Jedna stavka na ekranu Kontrole: šta nije prošlo, zašto i gdje se rješava. */
final class ControlItem
{
    public function __construct(
        public readonly string $code,
        public readonly string $severity, // bad | warn | info
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $url,
        public readonly string $action,
    ) {}

    public function severityRank(): int
    {
        return ['bad' => 0, 'warn' => 1, 'info' => 2][$this->severity] ?? 3;
    }
}
