<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Scanner;

/**
 * The part of PHP 8's PhpToken the extractor needs, on PHP 7.4: token_get_all() with names merged
 * the way PHP 8 tokenizes them (`A\B` is T_NAME_QUALIFIED, `\f` is T_NAME_FULLY_QUALIFIED), so the
 * extractor reads the same tokens on every PHP version.
 */
final class Token
{
    /** @var int */
    public $id;

    /** @var string */
    public $text;

    /** @var int */
    public $line;

    public function __construct(int $id, string $text, int $line)
    {
        $this->id = $id;
        $this->text = $text;
        $this->line = $line;
    }

    /** @param int|string|array<int|string> $kind */
    public function is($kind): bool
    {
        foreach ((array) $kind as $k) {
            if (\is_int($k) ? $this->id === $k : $this->text === $k) {
                return true;
            }
        }

        return false;
    }

    /** @return list<self> */
    public static function tokenize(string $code, int $flags = 0): array
    {
        self::defineConstants();
        if (\PHP_VERSION_ID >= 80000) {
            $out = [];
            foreach (\PhpToken::tokenize($code, $flags) as $t) {
                $out[] = new self($t->id, $t->text, $t->line);
            }

            return $out;
        }

        $raw = token_get_all($code, $flags);
        $out = [];
        $line = 1;
        $count = \count($raw);
        for ($i = 0; $i < $count; ++$i) {
            $t = $raw[$i];
            if (\is_string($t)) {
                $out[] = new self(\ord($t), $t, $line);
                continue;
            }
            [$id, $text, $line] = $t;
            if (T_STRING === $id || T_NS_SEPARATOR === $id) {
                $name = $text;
                $start = $line;
                $j = $i + 1;
                while ($j < $count && \is_array($raw[$j]) && \in_array($raw[$j][0], [T_STRING, T_NS_SEPARATOR], true)) {
                    $name .= $raw[$j][1];
                    ++$j;
                }
                if ($j - 1 > $i || T_NS_SEPARATOR === $id) {
                    $i = $j - 1;
                    $kind = str_starts_with($name, '\\') ? T_NAME_FULLY_QUALIFIED : T_NAME_QUALIFIED;
                    $out[] = new self($kind, $name, $start);
                    continue;
                }
            }
            $out[] = new self($id, $text, $line);
        }

        return $out;
    }

    /** Token ids PHP 7.4 does not have; values outside the real ranges, never produced by token_get_all(). */
    private static function defineConstants(): void
    {
        foreach (['T_NAME_QUALIFIED' => 20001, 'T_NAME_FULLY_QUALIFIED' => 20002, 'T_NAME_RELATIVE' => 20003, 'T_NULLSAFE_OBJECT_OPERATOR' => 20004, 'T_ENUM' => 20005] as $name => $value) {
            if (!\defined($name)) {
                \define($name, $value);
            }
        }
    }
}
