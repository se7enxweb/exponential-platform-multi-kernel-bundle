<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/** A global symbol a code tree declares: a function, a class-like or a constant. */
final class Symbol
{
    /**
     * @readonly
     */
    public string $kind;
    /**
     * @readonly
     */
    public string $name;
    /**
     * @readonly
     */
    public string $file;
    /**
     * @readonly
     */
    public int $line;
    /**
     * @readonly
     */
    public bool $guarded;
    /**
     * @readonly
     */
    public bool $bundled = false;
    /**
     * @var string
     */
    public const FUNCTION = 'function';
    /**
     * @var string
     */
    public const CLASS_LIKE = 'class';
    /**
     * @var string
     */
    public const CONSTANT = 'constant';

    public function __construct(string $kind, string $name, string $file, int $line, bool $guarded, bool $bundled = false)
    {
        $this->kind = $kind;
        $this->name = $name;
        $this->file = $file;
        $this->line = $line;
        $this->guarded = $guarded;
        $this->bundled = $bundled;
    }

    /** Functions and classes are case-insensitive in PHP, constants are not. */
    public function key(): string
    {
        return $this->kind . ':' . (self::CONSTANT === $this->kind ? $this->name : strtolower($this->name));
    }

    /** @return array{kind: string, name: string, file: string, line: int, guarded: bool, bundled?: bool} */
    public function toArray(): array
    {
        $out = ['kind' => $this->kind, 'name' => $this->name, 'file' => $this->file, 'line' => $this->line, 'guarded' => $this->guarded];
        if ($this->bundled) {
            $out['bundled'] = true;
        }

        return $out;
    }

    /** @param array{kind: string, name: string, file: string, line: int, guarded: bool, bundled?: bool} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['kind'], $data['name'], $data['file'], $data['line'], $data['guarded'], $data['bundled'] ?? false);
    }

    public function withBundled(bool $bundled): self
    {
        return new self($this->kind, $this->name, $this->file, $this->line, $this->guarded, $bundled);
    }
}
