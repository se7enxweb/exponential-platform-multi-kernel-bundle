<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * Finds the global symbols one PHP file declares, with the tokenizer only (no code is loaded).
 *
 * - functions: named `function` declarations outside class bodies, with their namespace
 * - class-likes: class, interface, trait and enum declarations, with their namespace
 * - constants: namespace-level `const` and `define('NAME', ...)` with a literal name
 *
 * A declaration inside an `if` whose condition calls function_exists, class_exists,
 * interface_exists, trait_exists, enum_exists or defined is "guarded": it never fatals, but the
 * copy that loads first wins silently.
 */
final class SymbolExtractor
{
    /**
     * @var mixed[]
     */
    private const GUARDS = ['function_exists', 'class_exists', 'interface_exists', 'trait_exists', 'enum_exists', 'defined'];

    /** @return list<Symbol> */
    public function extract(string $code, string $file = '-'): array
    {
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\Throwable $exception) {
            $tokens = token_get_all($code);
        }
        $tokens = array_values(array_filter(
            $tokens,
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG]),
        ));

        $symbols = [];
        $namespace = '';
        $braceStack = [];       // one entry per open brace: 'class', 'guard' or 'block'
        $altStack = [];         // `if (...):` ... `endif;` blocks
        $pendingOpener = null;  // what the next "{" opens
        $guardNext = false;     // a braceless guarded `if (...) statement;`
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $t = $tokens[$i];
            $inClass = \in_array('class', $braceStack, true);
            $guarded = $guardNext || \in_array('guard', $braceStack, true) || \in_array('guard', $altStack, true);

            // `use function a\b;` and `use const A;` import names, they declare nothing.
            if ($t->is(T_USE) && isset($tokens[$i + 1]) && $tokens[$i + 1]->is([T_FUNCTION, T_CONST])) {
                while ($i < $count && ';' !== (is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i])) {
                    ++$i;
                }
                continue;
            }

            if ($t->is(T_NAMESPACE) && isset($tokens[$i + 1]) && $tokens[$i + 1]->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = is_array($tokens[$i + 1]) ? $tokens[$i + 1][1] : $tokens[$i + 1];
                ++$i;
                continue;
            }
            if ($t->is(T_NAMESPACE) && isset($tokens[$i + 1]) && '{' === (is_array($tokens[$i + 1]) ? $tokens[$i + 1][1] : $tokens[$i + 1])) {
                $namespace = '';
                continue;
            }

            if ($t->is(T_IF) || $t->is(T_ELSEIF)) {
                [$isGuard, $end] = $this->readCondition($tokens, $i + 1);
                $i = $end;
                $next = (is_array($tokens[$i + 1]) ? $tokens[$i + 1][1] : $tokens[$i + 1]) ?? '';
                if ('{' === $next) {
                    $pendingOpener = $isGuard ? 'guard' : 'block';
                } elseif (':' === $next) {
                    if ($t->is(T_IF)) {
                        $altStack[] = $isGuard ? 'guard' : 'block';
                    }
                    ++$i;
                } else {
                    $guardNext = $guardNext || $isGuard;
                }
                continue;
            }

            if ($t->is(T_ENDIF)) {
                array_pop($altStack);
                continue;
            }

            if ($t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $prev = $tokens[$i - 1] ?? null;
                if (null !== $prev && $prev->is(T_DOUBLE_COLON)) {
                    continue; // Foo::class
                }
                if (null !== $prev && $prev->is(T_NEW)) {
                    $pendingOpener = 'class'; // new class { ... }: its methods are not globals
                    continue;
                }
                $nameToken = $tokens[$i + 1] ?? null;
                if (null !== $nameToken && $nameToken->is(T_STRING)) {
                    if (!$inClass) {
                        $symbols[] = new Symbol(Symbol::CLASS_LIKE, self::qualify($namespace, is_array($nameToken) ? $nameToken[1] : $nameToken), $file, $t->line, $guarded);
                    }
                }
                $guardNext = false;
                $pendingOpener = 'class';
                continue;
            }

            if ($t->is(T_FUNCTION) && !$inClass) {
                $j = $i + 1;
                if (isset($tokens[$j]) && '&' === (is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j])) {
                    ++$j;
                }
                if (isset($tokens[$j]) && $tokens[$j]->is(T_STRING) && isset($tokens[$j + 1]) && '(' === (is_array($tokens[$j + 1]) ? $tokens[$j + 1][1] : $tokens[$j + 1])) {
                    $symbols[] = new Symbol(Symbol::FUNCTION, self::qualify($namespace, is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j]), $file, $t->line, $guarded);
                }
                $guardNext = false;
                $pendingOpener = 'block';
                continue;
            }

            if ($t->is(T_CONST) && !$inClass) {
                $nameToken = $tokens[$i + 1] ?? null;
                if (null !== $nameToken && $nameToken->is(T_STRING)) {
                    $symbols[] = new Symbol(Symbol::CONSTANT, self::qualify($namespace, is_array($nameToken) ? $nameToken[1] : $nameToken), $file, $t->line, $guarded);
                }
                continue;
            }

            if ($t->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && 'define' === strtolower(ltrim(is_array($t) ? $t[1] : $t, '\\')) && isset($tokens[$i + 1], $tokens[$i + 2])
                && '(' === (is_array($tokens[$i + 1]) ? $tokens[$i + 1][1] : $tokens[$i + 1]) && $tokens[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $prev = $tokens[$i - 1] ?? null;
                if (null === $prev || !$prev->is([T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR])) {
                    $name = ltrim((string) substr(is_array($tokens[$i + 2]) ? $tokens[$i + 2][1] : $tokens[$i + 2], 1, -1), '\\');
                    $symbols[] = new Symbol(Symbol::CONSTANT, $name, $file, $t->line, $guarded || $this->defineIsGuarded($tokens, $i));
                }
                continue;
            }

            if ('{' === (is_array($t) ? $t[1] : $t) || $t->is(T_CURLY_OPEN) || $t->is(T_DOLLAR_OPEN_CURLY_BRACES)) {
                $braceStack[] = '{' === (is_array($t) ? $t[1] : $t) ? ($pendingOpener ?? 'block') : 'block';
                $pendingOpener = null;
                continue;
            }
            if ('}' === (is_array($t) ? $t[1] : $t)) {
                array_pop($braceStack);
                continue;
            }
            if (';' === (is_array($t) ? $t[1] : $t)) {
                $pendingOpener = null;
                $guardNext = false;
            }
        }

        return $symbols;
    }

    /**
     * Reads a parenthesized condition starting at $start.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array{bool, int} whether it calls a guard function, and the index of the closing ")"
     */
    private function readCondition(array $tokens, int $start): array
    {
        $depth = 0;
        $isGuard = false;
        $count = \count($tokens);
        for ($j = $start; $j < $count; ++$j) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if ('(' === $text) {
                ++$depth;
            } elseif (')' === $text) {
                --$depth;
                if (0 === $depth) {
                    return [$isGuard, $j];
                }
            } elseif ($tokens[$j]->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && \in_array(strtolower(ltrim($text, '\\')), self::GUARDS, true)) {
                $isGuard = true;
            }
        }

        return [$isGuard, $count - 1];
    }

    /**
     * `defined('X') || define('X', 1);` and `if (!defined('X')) define(...);` without braces.
     *
     * @param list<\PhpToken> $tokens
     */
    private function defineIsGuarded(array $tokens, int $i): bool
    {
        for ($j = $i - 1; $j >= 0 && $j >= $i - 12; --$j) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if (';' === $text || '{' === $text || '}' === $text) {
                return false;
            }
            if ($tokens[$j]->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && 'defined' === strtolower(ltrim($text, '\\'))) {
                return true;
            }
        }

        return false;
    }

    private static function qualify(string $namespace, string $name): string
    {
        return '' === $namespace ? $name : $namespace . '\\' . $name;
    }
}
