<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

final class Collision
{
    public const string FATAL = 'fatal';
    public const string SHADOW = 'shadow';
    public const string BENIGN = 'benign';
    /** A class only one side ships as an autoload-only copy; the platform's copy wins. */
    public const string BUNDLED = 'bundled';

    public function __construct(
        public readonly Symbol $a,
        public readonly Symbol $b,
        public readonly string $severity,
    ) {
    }

    public function isClash(): bool
    {
        return self::BENIGN !== $this->severity && self::BUNDLED !== $this->severity;
    }

    public function rank(): int
    {
        return match ($this->severity) {
            self::FATAL => 0,
            self::SHADOW => 1,
            self::BUNDLED => 2,
            default => 3,
        };
    }
}
