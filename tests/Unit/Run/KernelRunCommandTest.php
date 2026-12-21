<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Run;

use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\ExitCode;
use Exponential\MultiKernel\Console\KernelRunCommand;
use Exponential\MultiKernel\Kernel\InstanceConfig;
use Exponential\MultiKernel\Run\PhpBinary;
use Exponential\MultiKernel\Run\ProcessExecutorInterface;
use Exponential\MultiKernel\Run\RunContext;
use Exponential\MultiKernel\Run\RunProviderInterface;
use Exponential\MultiKernel\Run\RunSpec;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class KernelRunCommandTest extends TestCase
{
    private string $dir;
    /** @var list<array{list<string>, string, array<string, string>}> */
    private array $executed = [];
    private ?RunContext $context = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mkb-run-' . bin2hex(random_bytes(4));
        (new ConfigFile($this->dir . '/config/packages/exponential_multi_kernel.yaml'))->write(['instances' => [
            'blog' => ['kernel' => 'wordpress', 'mode' => 'in-process', 'root' => '/srv/wp'],
            'news' => ['kernel' => 'wordpress', 'mode' => 'proxy', 'options' => ['pool_user' => 'news-user']],
            'docs' => ['kernel' => 'generic', 'mode' => 'proxy'],
        ]]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function tester(int $exit = 0): CommandTester
    {
        $executed = &$this->executed;
        $context = &$this->context;
        $provider = new class($context) implements RunProviderInterface {
            private ?RunContext $context;

            public function __construct(?RunContext &$context)
            {
                $this->context = &$context;
            }

            public function supports(string $kernel): bool
            {
                return 'wordpress' === $kernel;
            }

            public function cronArguments(): array
            {
                return ['cron', 'event', 'run', '--due-now'];
            }

            public function refuse(array $args): ?string
            {
                return ['plugin', 'install'] === \array_slice($args, 0, 2) ? 'Use Composer.' : null;
            }

            public function spec(RunContext $context): RunSpec
            {
                $this->context = $context;

                return new RunSpec(array_merge(['/opt/wp-cli.phar', '--path=' . ($context->instance['root'] ?? '/x')], $context->args), '/srv', ['WP_CONFIG_PATH' => '/srv/run/wp-config.php']);
            }
        };
        $executor = new class($executed, $exit) implements ProcessExecutorInterface {
            private array $executed;
            private int $exit;

            public function __construct(array &$executed, int $exit)
            {
                $this->executed = &$executed;
                $this->exit = $exit;
            }

            public function execute(array $command, string $cwd, array $env, callable $output): int
            {
                $this->executed[] = [$command, $cwd, $env];
                $output('out', "ran\n");

                return $this->exit;
            }
        };
        $configs = new class implements ContainerInterface {
            /**
             * @return mixed
             */
            public function get(string $id)
            {
                return new InstanceConfig(['kernel' => 'wordpress', 'mode' => 'in-process', 'root' => '/srv/wp-resolved']);
            }

            public function has(string $id): bool
            {
                return 'blog' === $id;
            }
        };

        return new CommandTester(new KernelRunCommand(new ConfigFile($this->dir . '/config/packages/exponential_multi_kernel.yaml'), $configs, [$provider], $executor, $this->dir));
    }

    public function testPassthroughKeepsTheExitCodeAndUsesResolvedConfig(): void
    {
        $t = $this->tester(7);
        self::assertSame(7, $t->execute(['name' => 'blog', 'args' => ['option', 'get', 'home']]));
        [$command, $cwd, $env] = $this->executed[0];
        self::assertSame([PHP_BINARY, '/opt/wp-cli.phar', '--path=/srv/wp-resolved', 'option', 'get', 'home'], $command);
        self::assertSame('/srv/run/wp-config.php', $env['WP_CONFIG_PATH']);
        self::assertStringContainsString('ran', $t->getDisplay());
    }

    public function testCronAndRefusal(): void
    {
        $t = $this->tester();
        $t->execute(['name' => 'blog', '--cron' => true]);
        self::assertSame(['cron', 'event', 'run', '--due-now'], ($nullsafeVariable1 = $this->context) ? $nullsafeVariable1->args : null);
        self::assertTrue($this->context->cron);
        self::assertSame(ExitCode::REFUSED, $t->execute(['name' => 'blog', 'args' => ['plugin', 'install', 'akismet']]));
        self::assertCount(1, $this->executed, 'a refused command never starts');
        self::assertSame(ExitCode::REFUSED, $t->execute(['name' => 'docs', 'args' => ['x']]), 'no CLI for this kernel');
        self::assertSame(ExitCode::REFUSED, $t->execute(['name' => 'nope']));
    }

    public function testProxyRunsAsThePoolUserWhenRoot(): void
    {
        $t = $this->tester();
        $t->execute(['name' => 'news', 'args' => ['cache', 'flush'], '--print' => true]);
        $line = $t->getDisplay();
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            self::assertStringStartsWith("'runuser' '-u' 'news-user' '--'", $line);
        } else {
            self::assertStringNotContainsString('runuser', $line);
        }
        self::assertSame([], $this->executed, '--print runs nothing');
    }

    public function testPrintTimer(): void
    {
        $t = $this->tester();
        $t->execute(['name' => 'blog', '--cron' => true, '--print-timer' => true, '--site' => 'www.example.com']);
        $text = $t->getDisplay();
        self::assertStringContainsString('exp-mk-www-example-com-blog-cron.timer', $text);
        self::assertStringContainsString('ExecStart=' . $this->dir . '/bin/console exponential:kernel:run blog --cron --no-interaction', $text);
        self::assertStringContainsString('OnUnitActiveSec=5min', $text);
        self::assertSame([], $this->executed);
    }

    public function testPhpBinary(): void
    {
        self::assertSame(PHP_BINARY, PhpBinary::find(null));
        self::assertSame(PHP_BINARY, PhpBinary::find(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION));
        $root = sys_get_temp_dir() . '/mkb-php-' . bin2hex(random_bytes(3));
        (new Filesystem())->dumpFile($root . '/opt/plesk/php/5.6/bin/php', '');
        self::assertSame('/opt/plesk/php/5.6/bin/php', PhpBinary::find('5.6', $root));
        (new Filesystem())->remove($root);
        $this->expectException(\RuntimeException::class);
        PhpBinary::find('5.1', $root);
    }
}
