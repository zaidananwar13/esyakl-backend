<?php

namespace App\Support\Monitoring;

final class CheckResult
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $level,
        public readonly string $message,
    ) {}

    public static function ok(string $key, string $label, string $message): self
    {
        return new self($key, $label, self::OK, $message);
    }

    public static function warning(string $key, string $label, string $message): self
    {
        return new self($key, $label, self::WARNING, $message);
    }

    public static function critical(string $key, string $label, string $message): self
    {
        return new self($key, $label, self::CRITICAL, $message);
    }

    public function isOk(): bool
    {
        return $this->level === self::OK;
    }

    public function icon(): string
    {
        return match ($this->level) {
            self::CRITICAL => '🔴',
            self::WARNING => '🟡',
            default => '✅',
        };
    }

    public function line(): string
    {
        return "{$this->icon()} {$this->label}: {$this->message}";
    }
}
