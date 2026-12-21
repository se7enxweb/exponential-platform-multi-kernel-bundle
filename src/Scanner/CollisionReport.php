<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

final class CollisionReport
{
    /**
     * @readonly
     */
    public string $older;
    /**
     * @readonly
     */
    public string $newer;
    /**
     * @var list<Collision>
     *
     * @readonly
     */
    public array $collisions;

    /** @param list<Collision> $collisions */
    public function __construct(string $older, string $newer, array $collisions)
    {
        $this->older = $older;
        $this->newer = $newer;
        $this->collisions = $collisions;
    }

    public function hasClash(): bool
    {
        foreach ($this->collisions as $c) {
            if ($c->isClash()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = [Collision::FATAL => 0, Collision::SHADOW => 0, Collision::BUNDLED => 0, Collision::BENIGN => 0];
        foreach ($this->collisions as $c) {
            ++$counts[$c->severity];
        }

        return $counts;
    }

    /** The instance that has to move to proxy: the newer one (decision 39), or null without a clash. */
    public function proxyCandidate(): ?string
    {
        return $this->hasClash() ? $this->newer : null;
    }

    /** @return array<string, mixed> */
    public function toArray(int $limit = 200): array
    {
        $rows = [];
        foreach (\array_slice($this->collisions, 0, $limit) as $c) {
            $rows[] = [
                'severity' => $c->severity,
                'kind' => $c->a->kind,
                'name' => $c->a->name,
                $this->older => $c->a->file . ':' . $c->a->line . ($c->a->guarded ? ' (guarded)' : ''),
                $this->newer => $c->b->file . ':' . $c->b->line . ($c->b->guarded ? ' (guarded)' : ''),
            ];
        }

        return [
            'older' => $this->older,
            'newer' => $this->newer,
            'clash' => $this->hasClash(),
            'proxy' => $this->proxyCandidate(),
            'counts' => $this->counts(),
            'collisions' => $rows,
        ];
    }
}
