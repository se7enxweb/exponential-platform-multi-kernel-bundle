<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/** A global symbol a code tree declares: a function, a class-like or a constant. */
final class Symbol
{
    public const string FUNCTION = 'function';
    public const string CLASS_LIKE = 'class';
    public const string CONSTANT = 'constant';

    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly bool $guarded,
    ) {
    }

    /** Functions and classes are case-insensitive in PHP, constants are not. */
    public function key(): string
    {
        return $this->kind . ':' . (self::CONSTANT === $this->kind ? $this->name : strtolower($this->name));
    }

    /** @return array{kind: string, name: string, file: string, line: int, guarded: bool} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'name' => $this->name, 'file' => $this->file, 'line' => $this->line, 'guarded' => $this->guarded];
    }

    /** @param array{kind: string, name: string, file: string, line: int, guarded: bool} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['kind'], $data['name'], $data['file'], $data['line'], $data['guarded']);
    }
}
