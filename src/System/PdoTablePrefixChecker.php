<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\System;

/** MySQL/MariaDB through PDO, from a URL like DATABASE_URL (mysql://user:pass@host:port/db). */
final class PdoTablePrefixChecker implements TablePrefixCheckerInterface
{
    public function tablesWithPrefix(string $dsn, string $prefix): ?array
    {
        $u = parse_url($dsn);
        if (false === $u || !\in_array($u['scheme'] ?? '', ['mysql', 'mariadb', 'pdo-mysql'], true) || empty($u['path'])) {
            return null;
        }
        try {
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s', $u['host'] ?? '127.0.0.1', $u['port'] ?? 3306, ltrim($u['path'], '/')),
                isset($u['user']) ? rawurldecode($u['user']) : null,
                isset($u['pass']) ? rawurldecode($u['pass']) : null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5],
            );
            $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([addcslashes($prefix, '\\_%') . '%']);

            return array_values(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        } catch (\PDOException $exception) {
            return null;
        }
    }
}
