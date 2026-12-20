<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * The global symbols of one kernel's code tree. It can be stored as JSON next to the instance, so
 * `kernel:add` and `kernel:doctor` compare against it without scanning the tree again.
 */
final class SymbolSet
{
    /**
     * @readonly
     */
    public string $label;
    /** @var array<string, Symbol> first declaration per key */
    private array $symbols = [];

    private int $files = 0;

    private int $skipped = 0;

    public function __construct(string $label)
    {
        $this->label = $label;
    }

    public function add(Symbol $symbol): void
    {
        $key = $symbol->key();
        if (!isset($this->symbols[$key])) {
            $this->symbols[$key] = $symbol;

            return;
        }
        // Keep the unguarded copy when one exists: it is the one that decides whether a clash fatals.
        if ($this->symbols[$key]->guarded && !$symbol->guarded) {
            $this->symbols[$key] = $symbol;
        }
    }

    public function countFile(): void
    {
        ++$this->files;
    }

    public function countSkipped(): void
    {
        ++$this->skipped;
    }

    /** Files left out because they never load in a web request. */
    public function skipped(): int
    {
        return $this->skipped;
    }

    public function files(): int
    {
        return $this->files;
    }

    public function get(string $key): ?Symbol
    {
        return $this->symbols[$key] ?? null;
    }

    /** @return array<string, Symbol> */
    public function all(): array
    {
        return $this->symbols;
    }

    /** @return array<string, int> per kind */
    public function counts(): array
    {
        $counts = [Symbol::FUNCTION => 0, Symbol::CLASS_LIKE => 0, Symbol::CONSTANT => 0];
        foreach ($this->symbols as $symbol) {
            ++$counts[$symbol->kind];
        }

        return $counts;
    }

    public function toJson(): string
    {
        return json_encode([
            'label' => $this->label,
            'files' => $this->files,
            'skipped' => $this->skipped,
            'symbols' => array_map(static fn (Symbol $s): array => $s->toArray(), array_values($this->symbols)),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $set = new self((string) $data['label']);
        $set->files = (int) $data['files'];
        $set->skipped = (int) ($data['skipped'] ?? 0);
        foreach ($data['symbols'] as $row) {
            $set->add(Symbol::fromArray($row));
        }

        return $set;
    }
}
