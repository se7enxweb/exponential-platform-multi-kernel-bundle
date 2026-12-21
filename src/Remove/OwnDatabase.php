<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Remove;

use Exponential\MultiKernel\Add\AddStep;

/**
 * Purge of the tables in an instance's own database (or of its prefix there), for the bridges.
 * One step: dump into the backup, then drop; the rollback loads the dump again. The database
 * itself is never dropped, and nothing is planned when the database is the platform's own (unless
 * a prefix narrows it), when it is not MySQL/MariaDB, or when it cannot be reached; the reason
 * goes to the plan's notes instead. PHP 7.4 syntax: every branch.
 */
final class OwnDatabase
{
    /** @return list<string> what describe() reports */
    public static function describe(RemoveContext $context, ?string $dsn, string $prefix, string $label): array
    {
        if (null === $dsn) {
            return [];
        }
        $tables = self::tables($context, $dsn, $prefix);

        return null === $tables || [] === $tables ? [] : [sprintf('%s: %d tables%s in %s', $label, \count($tables), '' !== $prefix ? sprintf(' with prefix "%s"', $prefix) : '', self::where($dsn))];
    }

    /** @return list<AddStep> */
    public static function steps(RemoveContext $context, ?string $dsn, string $prefix, string $label): array
    {
        if (null === $dsn) {
            $context->notes[] = sprintf('%s: no database URL could be resolved; nothing of it is touched.', $label);

            return [];
        }
        if (!self::isMysql($dsn)) {
            $context->notes[] = sprintf('%s: %s is not MySQL/MariaDB; back it up and empty it by hand.', $label, self::where($dsn));

            return [];
        }
        if ('' === $prefix && null !== $context->platformDsn && self::sameDatabase($dsn, $context->platformDsn)) {
            $context->notes[] = sprintf('%s: %s is the platform\'s own database; it is never emptied.', $label, self::where($dsn));

            return [];
        }
        $tables = self::tables($context, $dsn, $prefix);
        if (null === $tables) {
            $context->notes[] = sprintf('%s: %s could not be reached; nothing of it is touched.', $label, self::where($dsn));

            return [];
        }
        if ([] === $tables) {
            return [];
        }
        $store = $context->tables;
        if (null === $store) {
            return [];
        }
        $file = $context->backupDir . '/database-' . preg_replace('/[^a-z0-9_.-]+/i', '-', strtolower($label)) . '.sql';

        return [new AddStep(
            'database',
            sprintf('dump %d tables of %s into the backup, then drop them', \count($tables), self::where($dsn)),
            ['database' => self::where($dsn), 'prefix' => $prefix, 'tables' => $tables, 'dump' => $file],
            static function () use ($store, $dsn, $tables, $file): void {
                if (!is_dir(\dirname($file)) && !mkdir(\dirname($file), 0700, true) && !is_dir(\dirname($file))) {
                    throw new \RuntimeException('Cannot create ' . \dirname($file));
                }
                $store->dump($dsn, $tables, $file);
                $store->drop($dsn, $tables);
            },
            static function () use ($store, $dsn, $file): void {
                if (is_file($file)) {
                    $store->restore($dsn, $file);
                }
            },
        )];
    }

    /** host:port/database, without credentials */
    public static function where(string $dsn): string
    {
        $u = parse_url($dsn);
        if (false === $u) {
            return 'the database';
        }

        return sprintf('%s://%s%s%s', $u['scheme'] ?? '?', $u['host'] ?? 'localhost', isset($u['port']) ? ':' . $u['port'] : '', $u['path'] ?? '');
    }

    public static function sameDatabase(string $a, string $b): bool
    {
        $x = parse_url($a);
        $y = parse_url($b);
        if (false === $x || false === $y) {
            return false;
        }
        $host = static function (array $u): string {
            $h = strtolower((string) ($u['host'] ?? 'localhost'));

            return 'localhost' === $h ? '127.0.0.1' : $h;
        };

        return $host($x) === $host($y)
            && (int) ($x['port'] ?? 3306) === (int) ($y['port'] ?? 3306)
            && trim((string) ($x['path'] ?? ''), '/') === trim((string) ($y['path'] ?? ''), '/');
    }

    private static function isMysql(string $dsn): bool
    {
        return \in_array(strtolower((string) parse_url($dsn, PHP_URL_SCHEME)), ['mysql', 'mariadb', 'pdo-mysql'], true);
    }

    /** @return list<string>|null */
    private static function tables(RemoveContext $context, string $dsn, string $prefix): ?array
    {
        if (null === $context->tables || !self::isMysql($dsn)) {
            return null;
        }

        return $context->tables->tablesWithPrefix($dsn, $prefix);
    }
}
