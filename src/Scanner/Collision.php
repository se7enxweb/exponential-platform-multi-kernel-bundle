<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

final class Collision
{
    /**
     * @readonly
     */
    public Symbol $a;
    /**
     * @readonly
     */
    public Symbol $b;
    /**
     * @readonly
     */
    public string $severity;
    /**
     * @var string
     */
    public const FATAL = 'fatal';
    /**
     * @var string
     */
    public const SHADOW = 'shadow';
    /**
     * @var string
     */
    public const BENIGN = 'benign';
    /**
     * A class only one side ships as an autoload-only copy; the platform's copy wins.
     *
     * @var string
     */
    public const BUNDLED = 'bundled';

    public function __construct(Symbol $a, Symbol $b, string $severity)
    {
        $this->a = $a;
        $this->b = $b;
        $this->severity = $severity;
    }

    public function isClash(): bool
    {
        return self::BENIGN !== $this->severity && self::BUNDLED !== $this->severity;
    }

    public function rank(): int
    {
        switch ($this->severity) {
            case self::FATAL:
                return 0;
            case self::SHADOW:
                return 1;
            case self::BUNDLED:
                return 2;
            default:
                return 3;
        }
    }
}
