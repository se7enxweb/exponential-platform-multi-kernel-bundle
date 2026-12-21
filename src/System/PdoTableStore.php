<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/**
 * MySQL/MariaDB through PDO, from a URL like DATABASE_URL. The dump is plain SQL that the mysql
 * client can read as well: one DROP/CREATE per table, then INSERTs of at most 200 rows each.
 */
final class PdoTableStore implements TableStoreInterface
{
    private const SEPARATOR = ";\n-- exp-mkb\n";

    public function tablesWithPrefix(string $dsn, string $prefix): ?array
    {
        return (new PdoTablePrefixChecker())->tablesWithPrefix($dsn, $prefix);
    }

    public function dump(string $dsn, array $tables, string $file): void
    {
        $pdo = self::connect($dsn);
        $out = fopen($file, 'x');
        if (false === $out) {
            throw new \RuntimeException('Cannot create ' . $file);
        }
        chmod($file, 0600);
        try {
            fwrite($out, "-- Exponential Platform Multi-Kernel Bridge: tables of one instance\nSET FOREIGN_KEY_CHECKS=0" . self::SEPARATOR);
            foreach ($tables as $table) {
                $q = self::quoteName($table);
                $create = self::query($pdo, 'SHOW CREATE TABLE ' . $q)->fetch(\PDO::FETCH_NUM);
                if (!\is_array($create)) {
                    throw new \RuntimeException('No CREATE TABLE for ' . $table);
                }
                fwrite($out, 'DROP TABLE IF EXISTS ' . $q . self::SEPARATOR . $create[1] . self::SEPARATOR);
                $rows = self::query($pdo, 'SELECT * FROM ' . $q);
                $rows->setFetchMode(\PDO::FETCH_ASSOC);
                $batch = [];
                $columns = null;
                foreach ($rows as $row) {
                    $columns ??= implode(', ', array_map([self::class, 'quoteName'], array_keys($row)));
                    $batch[] = '(' . implode(', ', array_map(static fn ($v): string => null === $v ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
                    if (200 === \count($batch)) {
                        fwrite($out, sprintf('INSERT INTO %s (%s) VALUES %s', $q, $columns, implode(",\n", $batch)) . self::SEPARATOR);
                        $batch = [];
                    }
                }
                if ([] !== $batch) {
                    fwrite($out, sprintf('INSERT INTO %s (%s) VALUES %s', $q, $columns, implode(",\n", $batch)) . self::SEPARATOR);
                }
            }
            fwrite($out, 'SET FOREIGN_KEY_CHECKS=1' . self::SEPARATOR);
        } finally {
            fclose($out);
        }
    }

    public function drop(string $dsn, array $tables): void
    {
        if ([] === $tables) {
            return;
        }
        $pdo = self::connect($dsn);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE ' . self::quoteName($table));
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    public function restore(string $dsn, string $file): void
    {
        $pdo = self::connect($dsn);
        foreach (explode(self::SEPARATOR, (string) file_get_contents($file)) as $statement) {
            // Values are escaped by PDO::quote() (newlines too), so the separator only occurs
            // between statements. Leading comment lines are dropped.
            $statement = trim((string) preg_replace('/\A(?:--[^\n]*\n)+/', '', ltrim($statement)));
            if ('' !== $statement) {
                $pdo->exec($statement);
            }
        }
    }

    private static function query(\PDO $pdo, string $sql): \PDOStatement
    {
        $statement = $pdo->query($sql);
        if (false === $statement) {
            throw new \RuntimeException('Query failed: ' . $sql);
        }

        return $statement;
    }

    private static function quoteName(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private static function connect(string $dsn): \PDO
    {
        $u = parse_url($dsn);
        if (false === $u || !\in_array($u['scheme'] ?? '', ['mysql', 'mariadb', 'pdo-mysql'], true) || empty($u['path'])) {
            throw new \RuntimeException('Only MySQL/MariaDB database URLs are supported for table backups.');
        }

        return new \PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $u['host'] ?? '127.0.0.1', $u['port'] ?? 3306, ltrim($u['path'], '/')),
            isset($u['user']) ? rawurldecode($u['user']) : null,
            isset($u['pass']) ? rawurldecode($u['pass']) : null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5],
        );
    }
}
