<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * The read model of content summaries (MKB-R25), one table `exp_mkb_summary` in the platform's
 * database (MySQL/MariaDB, PostgreSQL or SQLite through PDO). PHP 7.4 syntax: every branch.
 */
final class SummaryStore
{
    public const TABLE = 'exp_mkb_summary';

    /** @var \PDO|null */
    private $pdo;

    /** @var string|null */
    private $dsn;

    public function __construct(?string $databaseUrl = null, ?\PDO $pdo = null)
    {
        $this->dsn = $databaseUrl;
        $this->pdo = $pdo;
    }

    public function install(): void
    {
        $text = 'pgsql' === $this->driver() ? 'TEXT' : ('mysql' === $this->driver() ? 'LONGTEXT' : 'TEXT');
        $this->pdo()->exec(sprintf(
            'CREATE TABLE IF NOT EXISTS %s (instance VARCHAR(64) NOT NULL, id VARCHAR(190) NOT NULL, type VARCHAR(64) NOT NULL, title VARCHAR(500) NOT NULL, url VARCHAR(2000) NOT NULL, language VARCHAR(16) NOT NULL, summary %s NOT NULL, tags %s NOT NULL, visibility VARCHAR(16) NOT NULL, updated VARCHAR(20) NOT NULL, PRIMARY KEY (instance, id))',
            self::TABLE, $text, $text,
        ));
    }

    public function upsert(Summary $s): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $this->delete($s->instance, $s->id);
            $stmt = $pdo->prepare(sprintf('INSERT INTO %s (instance, id, type, title, url, language, summary, tags, visibility, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', self::TABLE));
            $stmt->execute([$s->instance, $s->id, $s->type, $s->title, $s->url, $s->language, $s->summary, (string) json_encode($s->tags), $s->visibility, $s->updated]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function delete(string $instance, string $id): bool
    {
        $stmt = $this->pdo()->prepare(sprintf('DELETE FROM %s WHERE instance = ? AND id = ?', self::TABLE));
        $stmt->execute([$instance, $id]);

        return $stmt->rowCount() > 0;
    }

    public function get(string $instance, string $id): ?Summary
    {
        $stmt = $this->pdo()->prepare(sprintf('SELECT * FROM %s WHERE instance = ? AND id = ?', self::TABLE));
        $stmt->execute([$instance, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return \is_array($row) ? self::row($row) : null;
    }

    /**
     * @param list<string> $visibilities the visibilities the reader may see (MKB-R28)
     *
     * @return list<Summary> newest first
     */
    public function search(array $visibilities, ?string $text = null, ?string $type = null, ?string $language = null, ?string $instance = null, int $limit = 50, int $offset = 0): array
    {
        if ([] === $visibilities) {
            return [];
        }
        $where = ['visibility IN (' . implode(', ', array_fill(0, \count($visibilities), '?')) . ')'];
        $args = $visibilities;
        foreach (['type' => $type, 'language' => $language, 'instance' => $instance] as $column => $value) {
            if (null !== $value && '' !== $value) {
                $where[] = $column . ' = ?';
                $args[] = $value;
            }
        }
        if (null !== $text && '' !== trim($text)) {
            foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
                $where[] = '(LOWER(title) LIKE ? OR LOWER(summary) LIKE ? OR LOWER(tags) LIKE ?)';
                $like = '%' . strtolower(addcslashes($word, '%_\\')) . '%';
                array_push($args, $like, $like, $like);
            }
        }
        $stmt = $this->pdo()->prepare(sprintf('SELECT * FROM %s WHERE %s ORDER BY updated DESC, instance, id LIMIT %d OFFSET %d', self::TABLE, implode(' AND ', $where), max(1, min(200, $limit)), max(0, $offset)));
        $stmt->execute($args);

        return array_values(array_map([self::class, 'row'], $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /** @param array<string, mixed> $row */
    private static function row(array $row): Summary
    {
        return new Summary((string) $row['instance'], (string) $row['id'], (string) $row['type'], (string) $row['title'], (string) $row['url'], (string) $row['language'], (string) $row['summary'], array_values(array_map('strval', (array) json_decode((string) $row['tags'], true))), (string) $row['visibility'], (string) $row['updated']);
    }

    private function driver(): string
    {
        return (string) $this->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    private function pdo(): \PDO
    {
        if (null === $this->pdo) {
            $this->pdo = self::connect((string) $this->dsn);
        }

        return $this->pdo;
    }

    /** mysql://, postgresql:// (pgsql://) or sqlite:///path URLs, as DATABASE_URL holds them. */
    public static function connect(string $url): \PDO
    {
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        // sqlite:///absolute/path (parse_url() cannot read a URL without a host).
        if (0 === strpos($url, 'sqlite://')) {
            return new \PDO('sqlite:' . substr($url, \strlen('sqlite://')), null, null, $options);
        }
        $u = parse_url($url);
        $scheme = strtolower((string) (\is_array($u) ? ($u['scheme'] ?? '') : ''));
        $user = isset($u['user']) ? rawurldecode($u['user']) : null;
        $pass = isset($u['pass']) ? rawurldecode($u['pass']) : null;
        $db = ltrim((string) ($u['path'] ?? ''), '/');
        if (\in_array($scheme, ['mysql', 'mariadb', 'pdo-mysql'], true)) {
            return new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $u['host'] ?? '127.0.0.1', $u['port'] ?? 3306, $db), $user, $pass, $options);
        }
        if (\in_array($scheme, ['postgresql', 'postgres', 'pgsql', 'pdo-pgsql'], true)) {
            return new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $u['host'] ?? '127.0.0.1', $u['port'] ?? 5432, $db), $user, $pass, $options);
        }
        throw new \InvalidArgumentException(sprintf('Unsupported database URL scheme "%s".', $scheme));
    }
}
