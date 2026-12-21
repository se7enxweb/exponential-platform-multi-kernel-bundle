<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Console;

use Exponential\MultiKernel\Add\AddRefusedException;
use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\ExitCode;
use Exponential\MultiKernel\Console\KernelRemoveCommand;
use Exponential\MultiKernel\Console\PlanWriter;
use Exponential\MultiKernel\Remove\InstanceData;
use Exponential\MultiKernel\Remove\MoveIntoBackup;
use Exponential\MultiKernel\Remove\OwnDatabase;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;
use Exponential\MultiKernel\System\TableStoreInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** kernel:remove: keep data by default, purge only after a backup and a typed confirmation. */
final class KernelRemoveCommandTest extends TestCase
{
    private string $dir;
    private ConfigFile $config;
    /** @var object{tables: array<string, string>, failDrop: bool} */
    private object $db;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-remove-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir($this->dir . '/config/packages');
        $fs->dumpFile($this->dir . '/wordpress/news/wp-content/uploads/a.jpg', 'jpeg');
        $fs->dumpFile($this->dir . '/wordpress/blog/wp-content/index.php', '<?php');
        $fs->dumpFile($this->dir . '/vendor/johnpbloch/wordpress-core/wp-load.php', '<?php');
        $this->config = new ConfigFile($this->dir . '/config/packages/exponential_multi_kernel.yaml');
        $this->config->write([
            'line' => '6.x',
            'instances' => [
                'blog' => ['kernel' => 'wordpress', 'version' => '6', 'mode' => 'in-process', 'root' => $this->dir . '/vendor/johnpbloch/wordpress-core', 'identity' => ['mode' => 'none'],
                    'options' => ['table_prefix' => 'wp_blog_', 'constants' => ['WP_CONTENT_DIR' => $this->dir . '/wordpress/blog/wp-content']]],
                'news' => ['kernel' => 'wordpress', 'version' => '6', 'mode' => 'proxy', 'root' => $this->dir . '/wordpress/news', 'identity' => ['mode' => 'none'],
                    'transport' => ['address' => 'unix:///run/php-fpm/x.sock'], 'options' => ['table_prefix' => 'wp_news_', 'pool_php' => '8.4']],
            ],
            'routes' => ['blog' => ['upstream' => 'blog', 'path' => '/blog'], 'news' => ['upstream' => 'news', 'path' => '/news'], 'news-host' => ['upstream' => 'news', 'host' => 'news.example.com']],
            'routing' => ['fallback' => ['news', 'blog']],
        ]);
        $this->db = new class {
            /** @var array<string, string> */
            public array $tables = ['wp_news_posts' => 'rows', 'wp_news_options' => 'rows', 'wp_blog_posts' => 'rows'];
            public bool $failDrop = false;
        };
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function store(): TableStoreInterface
    {
        return new class($this->db) implements TableStoreInterface {
            private object $db;

            public function __construct(object $db)
            {
                $this->db = $db;
            }

            public function tablesWithPrefix(string $dsn, string $prefix): ?array
            {
                return 'mysql://down/x' === $dsn ? null : array_values(array_filter(array_keys($this->db->tables), static fn (string $t): bool => 0 === strncmp($t, $prefix, strlen($prefix))));
            }

            public function dump(string $dsn, array $tables, string $file): void
            {
                file_put_contents($file, json_encode(array_intersect_key($this->db->tables, array_flip($tables))));
            }

            public function drop(string $dsn, array $tables): void
            {
                if ($this->db->failDrop) {
                    throw new \RuntimeException('drop failed');
                }
                $this->db->tables = array_diff_key($this->db->tables, array_flip($tables));
            }

            public function restore(string $dsn, string $file): void
            {
                $this->db->tables += json_decode((string) file_get_contents($file), true);
            }
        };
    }

    /** @param array<string, mixed> $input */
    private function remove(array $input, bool $interactive = false, array $answers = [], array $providers = []): CommandTester
    {
        $app = new Application();
        $app->setAutoExit(false);
        $command = new KernelRemoveCommand($this->config, new PlanWriter($this->dir . '/var/multi-kernel/plans'), $this->dir, $this->store(), null, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-20 12:00:00', new \DateTimeZone('UTC')), $providers);
        $app->add($command);
        $tester = new CommandTester($app->find('exponential:kernel:remove'));
        $tester->setInputs($answers);
        $tester->execute($input + ['name' => 'news', '--db-dsn' => 'mysql://u:p@db/x'], ['interactive' => $interactive]);

        return $tester;
    }

    public function testKeepDataRemovesTheRegistrationOnly(): void
    {
        self::assertSame(ExitCode::REFUSED, $this->remove([])->getStatusCode(), 'no terminal and no --yes');

        $t = $this->remove(['--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        $section = $this->config->read();
        self::assertSame(['blog'], array_keys($section['instances']));
        self::assertSame(['blog'], array_keys($section['routes']));
        self::assertSame(['blog'], $section['routing']['fallback']);
        self::assertFileExists($this->dir . '/wordpress/news/wp-content/uploads/a.jpg');
        self::assertCount(3, $this->db->tables);
        self::assertStringContainsString('The data stays in place', $t->getDisplay());
        self::assertDirectoryDoesNotExist($this->dir . '/var/multi-kernel/backup');
    }

    public function testDryRunAndRefuseIfData(): void
    {
        $before = (string) file_get_contents($this->config->path());
        $t = $this->remove(['--purge' => true, '--dry-run' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('drop 2 tables with prefix "wp_news_"', $t->getDisplay());
        self::assertSame($before, file_get_contents($this->config->path()));
        self::assertDirectoryDoesNotExist($this->dir . '/var');

        $t = $this->remove(['--refuse-if-data' => true, '--yes' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
        self::assertSame($before, file_get_contents($this->config->path()));

        $t = $this->remove(['--refuse-if-data' => true, '--yes' => true, '--db-dsn' => 'mysql://down/x']);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode(), 'tables that cannot be checked count as data');

        $outside = sys_get_temp_dir() . '/mkb-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        $section = $this->config->read();
        $section['instances']['portal'] = ['kernel' => 'joomla', 'version' => '6', 'mode' => 'proxy', 'root' => $outside, 'identity' => ['mode' => 'none']];
        $this->config->write($section);
        $t = $this->remove(['name' => 'portal', '--refuse-if-data' => true, '--yes' => true]);
        self::assertSame(ExitCode::REFUSED, $t->getStatusCode(), 'a directory outside the project counts too');
        rmdir($outside);
        $t = $this->remove(['name' => 'portal', '--refuse-if-data' => true, '--yes' => true]);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
    }

    public function testPurgeNeedsTheNameTypedBack(): void
    {
        $before = (string) file_get_contents($this->config->path());
        self::assertSame(ExitCode::REFUSED, $this->remove(['--purge' => true, '--yes' => true])->getStatusCode());
        self::assertSame(ExitCode::REFUSED, $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'blog'])->getStatusCode());
        self::assertSame(ExitCode::REFUSED, $this->remove(['--purge' => true])->getStatusCode(), 'no terminal');
        self::assertSame(ExitCode::REFUSED, $this->remove(['--purge' => true], true, ['yes'])->getStatusCode(), '"yes" is not the name');
        self::assertSame(ExitCode::REFUSED, $this->remove(['--purge' => true, '--db-dsn' => 'mysql://down/x', '--yes' => true, '--confirm-name' => 'news'])->getStatusCode(), 'tables that cannot be backed up');
        self::assertSame($before, file_get_contents($this->config->path()));
        self::assertCount(3, $this->db->tables);

        $t = $this->remove(['--purge' => true], true, ['news']);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
    }

    public function testPurgeBacksUpFirstThenTakesTheData(): void
    {
        $t = $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'news']);
        self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
        $backup = $this->dir . '/var/multi-kernel/backup/20261220T120000Z-news';
        self::assertFileExists($backup . '/exponential_multi_kernel.yaml');
        self::assertSame(['wp_news_posts', 'wp_news_options'], array_keys(json_decode((string) file_get_contents($backup . '/tables.sql'), true)));
        self::assertSame('jpeg', file_get_contents($backup . '/files/wordpress/news/wp-content/uploads/a.jpg'));
        self::assertDirectoryDoesNotExist($this->dir . '/wordpress/news');
        self::assertSame(['wp_blog_posts'], array_keys($this->db->tables));
        $manifest = json_decode((string) file_get_contents($backup . '/manifest.json'), true);
        self::assertSame(['news', 'news-host'], array_keys($manifest['routes']));
        self::assertFileExists($this->dir . '/wordpress/blog/wp-content/index.php', 'the other instance is untouched');
        self::assertFileExists($this->dir . '/vendor/johnpbloch/wordpress-core/wp-load.php');
        self::assertSame(['blog'], array_keys($this->config->read()['instances']));
    }

    public function testFailedPurgeIsUndone(): void
    {
        $before = (string) file_get_contents($this->config->path());
        $this->db->failDrop = true;
        $t = $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'news']);
        self::assertSame(ExitCode::ROLLED_BACK, $t->getStatusCode(), $t->getDisplay());
        self::assertSame($before, file_get_contents($this->config->path()));
        self::assertFileExists($this->dir . '/wordpress/news/wp-content/uploads/a.jpg');
        self::assertCount(3, $this->db->tables);
    }

    public function testInstanceDataOnlyPurgesTheInstancesOwnDirectories(): void
    {
        $section = $this->config->read();
        $outside = sys_get_temp_dir() . '/mkb-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        $blog = InstanceData::paths('wordpress', 'blog', $section['instances']['blog'], $this->dir, ['news' => $section['instances']['news']]);
        self::assertSame([realpath($this->dir . '/wordpress/blog')], $blog['inside'], 'vendor/ is never an instance directory; wp-content goes with its parent');

        $joomla = InstanceData::paths('joomla', 'portal', ['root' => $outside], $this->dir);
        self::assertSame([], $joomla['inside']);
        self::assertSame([realpath($outside)], $joomla['outside']);

        $nested = InstanceData::paths('wordpress', 'all', ['root' => $this->dir . '/wordpress'], $this->dir, ['news' => $section['instances']['news']]);
        self::assertSame([realpath($this->dir . '/wordpress')], $nested['shared'], 'a directory holding another instance is left alone');
        rmdir($outside);
    }

    public function testLegacyAndUnknownInstancesAreRefused(): void
    {
        $app = new Application();
        $app->add(new KernelRemoveCommand($this->config, new PlanWriter($this->dir . '/var/p'), $this->dir, $this->store()));
        foreach (['legacy', 'nope'] as $name) {
            $tester = new CommandTester($app->find('exponential:kernel:remove'));
            self::assertSame(ExitCode::REFUSED, $tester->execute(['name' => $name, '--yes' => true]));
        }
    }

    private function provider(string $companion, bool $refuse = false): RemoveStepProviderInterface
    {
        return new class($companion, $refuse) implements RemoveStepProviderInterface {
            private string $companion;
            private bool $refuse;

            public function __construct(string $companion, bool $refuse)
            {
                $this->companion = $companion;
                $this->refuse = $refuse;
            }

            public function supports(string $kernel): bool
            {
                return 'wordpress' === $kernel;
            }

            public function describe(RemoveContext $context): array
            {
                $context->tablesHandled = true;

                return array_merge(['companion in ' . $this->companion], OwnDatabase::describe($context, 'mysql://u:p@other/own', 'wp_news_', 'own database'));
            }

            public function removeSteps(RemoveContext $context): array
            {
                if ($this->refuse) {
                    throw new AddRefusedException('cannot back up the own database');
                }
                $steps = OwnDatabase::steps($context, 'mysql://u:p@other/own', 'wp_news_', 'own database');
                $steps[] = MoveIntoBackup::step($context, 'companion', 'move the companion', [$this->companion => 'companion']);
                $steps = array_merge($steps, OwnDatabase::steps($context, 'mysql://u:p@db/x', '', 'platform database'));
                $steps = array_merge($steps, OwnDatabase::steps($context, 'pgsql://u:p@pg/x', '', 'pg database'));

                return array_values(array_filter($steps));
            }
        };
    }

    public function testBridgeStepsAndGeneratedFilesFollowTheSameRules(): void
    {
        $outside = sys_get_temp_dir() . '/mkb-companion-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->dumpFile($outside . '/plugin.php', '<?php');
        $fs->dumpFile($this->dir . '/var/multi-kernel/secrets/news-keys.json', '{}');
        $fs->dumpFile($this->dir . '/var/multi-kernel/secrets/newsletter-keys.json', '{}');
        $fs->dumpFile($this->dir . '/var/multi-kernel/system/news/php-fpm-pool.conf', '; pool');
        $_SERVER['DATABASE_URL'] = 'mysql://u:p@db/x';
        try {
            $before = (string) file_get_contents($this->config->path());
            $t = $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'news'], false, [], [$this->provider($outside, true)]);
            self::assertSame(ExitCode::REFUSED, $t->getStatusCode(), 'a bridge that cannot back up refuses the purge');
            self::assertSame($before, file_get_contents($this->config->path()));

            $t = $this->remove(['--refuse-if-data' => true, '--yes' => true, '--db-dsn' => 'mysql://down/x'], false, [], [$this->provider($outside)]);
            self::assertSame(ExitCode::REFUSED, $t->getStatusCode());
            self::assertStringContainsString('Bridge:      companion in', $t->getDisplay());

            $t = $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'news'], false, [], [$this->provider($outside)]);
            self::assertSame(ExitCode::OK, $t->getStatusCode(), $t->getDisplay());
            $display = $t->getDisplay();
            self::assertStringContainsString('Tables:      with the bridge', $display);
            self::assertStringContainsString("platform database: mysql://db/x is the platform's own database; it is never emptied.", $display);
            self::assertStringContainsString('pg database: pgsql://pg/x is not MySQL/MariaDB', $display);
            $backup = $this->dir . '/var/multi-kernel/backup/20261220T120000Z-news';
            self::assertFileExists($backup . '/database-own-database.sql');
            self::assertFileExists($backup . '/companion/plugin.php');
            self::assertFileDoesNotExist($outside . '/plugin.php');
            self::assertFileExists($backup . '/var/secrets/news-keys.json');
            self::assertFileExists($backup . '/var/system/news/php-fpm-pool.conf');
            self::assertFileExists($this->dir . '/var/multi-kernel/secrets/newsletter-keys.json', 'another instance\'s keys stay');
            self::assertSame(['wp_blog_posts'], array_keys($this->db->tables));
        } finally {
            unset($_SERVER['DATABASE_URL']);
            $fs->remove($outside);
        }
    }

    public function testFailedBridgeStepsAreUndone(): void
    {
        $outside = sys_get_temp_dir() . '/mkb-companion-' . bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->dumpFile($outside . '/plugin.php', '<?php');
        $fs->dumpFile($this->dir . '/var/multi-kernel/secrets/news-keys.json', '{}');
        $this->db->failDrop = true;
        try {
            $t = $this->remove(['--purge' => true, '--yes' => true, '--confirm-name' => 'news'], false, [], [$this->provider($outside)]);
            self::assertSame(ExitCode::ROLLED_BACK, $t->getStatusCode(), $t->getDisplay());
            self::assertFileExists($outside . '/plugin.php');
            self::assertFileExists($this->dir . '/var/multi-kernel/secrets/news-keys.json');
            self::assertFileExists($this->dir . '/wordpress/news/wp-content/uploads/a.jpg');
            self::assertCount(3, $this->db->tables);
        } finally {
            $fs->remove($outside);
        }
    }
}
