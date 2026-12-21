<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Compares the global symbols of two kernels that would share one PHP process (decision 39).
 *
 * Severity of a symbol both sides declare:
 * - fatal:   both declare it unguarded ("Cannot redeclare", "Cannot declare class")
 * - shadow:  one side guards it; the copy that loads first wins silently, so behaviour changes
 * - benign:  both sides guard it (polyfills of the same PHP function)
 * - bundled: a class one side ships as an autoload-only copy ({@see BundledLibraries}); the
 *            platform's copy loads, the kernel runs against it: a version check, not a clash
 *
 * Constants never fatal (PHP warns), so an unguarded double `define` is a shadow.
 * Fatal and shadow are clashes; any clash moves the newer kernel to proxy.
 */
final class CollisionScanner
{
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $ignore = [];

    /**
     * Symbols that are expected to exist on both sides with the same meaning and that PHP
     * itself provides polyfills for; listed by key.
     *
     * @param list<string> $ignore
     */
    public function __construct(array $ignore = [])
    {
        $this->ignore = $ignore;
    }

    public function compare(SymbolSet $older, SymbolSet $newer): CollisionReport
    {
        $collisions = [];
        $theirs = $newer->all();
        foreach ($older->all() as $key => $a) {
            if (!isset($theirs[$key]) || \in_array($key, $this->ignore, true)) {
                continue;
            }
            $b = $theirs[$key];
            $collisions[] = new Collision($a, $b, self::severity($a, $b));
        }
        usort($collisions, static fn (Collision $x, Collision $y): int => [$x->rank(), $x->a->key()] <=> [$y->rank(), $y->a->key()]);

        return new CollisionReport($older->label, $newer->label, $collisions);
    }

    public static function severity(Symbol $a, Symbol $b): string
    {
        if ($a->bundled || $b->bundled) {
            return Collision::BUNDLED;
        }
        if ($a->guarded && $b->guarded) {
            return Collision::BENIGN;
        }
        if (Symbol::CONSTANT === $a->kind) {
            return Collision::SHADOW;
        }
        if ($a->guarded || $b->guarded) {
            return Collision::SHADOW;
        }

        return Collision::FATAL;
    }
}
