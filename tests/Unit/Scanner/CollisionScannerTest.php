<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Scanner;

use Exponential\MultiKernel\Scanner\Collision;
use Exponential\MultiKernel\Scanner\CollisionScanner;
use Exponential\MultiKernel\Scanner\Symbol;
use Exponential\MultiKernel\Scanner\SymbolExtractor;
use Exponential\MultiKernel\Scanner\SymbolSet;
use Exponential\MultiKernel\Scanner\TreeScanner;
use PHPUnit\Framework\TestCase;

final class CollisionScannerTest extends TestCase
{
    /** @return array<string, Symbol> */
    private static function extract(string $code): array
    {
        $out = [];
        foreach ((new SymbolExtractor())->extract($code) as $s) {
            $out[$s->key()] = $s;
        }

        return $out;
    }

    public function testExtractsGlobalsAndSkipsMethodsAndClosures(): void
    {
        $s = self::extract(<<<'PHP'
            <?php
            function __($text) { return $text; }
            function &by_ref() {}
            const APP_VERSION = '1';
            define('WPINC', 'wp-includes');
            class WP_Post { public function __construct() {} function get() { $f = function () {}; } const X = 1; }
            interface Countable2 {}
            trait T1 {}
            enum Suit { case Hearts; }
            $x = new class { function inner() {} };
            echo Foo::class;
            PHP);
        self::assertArrayHasKey('function:__', $s);
        self::assertArrayHasKey('function:by_ref', $s);
        self::assertArrayHasKey('constant:APP_VERSION', $s);
        self::assertArrayHasKey('constant:WPINC', $s);
        self::assertArrayHasKey('class:wp_post', $s);
        self::assertArrayHasKey('class:countable2', $s);
        self::assertArrayHasKey('class:t1', $s);
        if (\PHP_VERSION_ID >= 80100) {
            self::assertArrayHasKey('class:suit', $s); // PHP 7.4 tokenizes `enum` as a name
        }
        self::assertArrayNotHasKey('function:get', $s);
        self::assertArrayNotHasKey('function:inner', $s);
        self::assertArrayNotHasKey('function:__construct', $s);
        self::assertArrayNotHasKey('constant:X', $s);
        self::assertCount(\PHP_VERSION_ID >= 80100 ? 8 : 7, $s);
    }

    public function testNamespaces(): void
    {
        $s = self::extract("<?php\nnamespace Illuminate\\Support;\nfunction value() {}\nclass Str {}\nconst A = 1;\n");
        self::assertArrayHasKey('function:illuminate\\support\\value', $s);
        self::assertArrayHasKey('class:illuminate\\support\\str', $s);
        self::assertArrayHasKey('constant:Illuminate\\Support\\A', $s);
    }

    public function testGuards(): void
    {
        $s = self::extract(<<<'PHP'
            <?php
            if (!function_exists('wp_mail')) :
                function wp_mail() {}
            endif;
            if (!function_exists('view')) {
                function view() {}
            }
            if ( ! defined( 'ABSPATH' ) ) define('ABSPATH', __DIR__);
            defined('WPINC') || define('WPINC', 'x');
            if (!class_exists('PHPMailer')) { class PHPMailer {} }
            if ($debug) { function debug_only() {} }
            function plain() {}
            PHP);
        self::assertTrue($s['function:wp_mail']->guarded);
        self::assertTrue($s['function:view']->guarded);
        self::assertTrue($s['constant:ABSPATH']->guarded);
        self::assertTrue($s['constant:WPINC']->guarded);
        self::assertTrue($s['class:phpmailer']->guarded);
        self::assertFalse($s['function:debug_only']->guarded);
        self::assertFalse($s['function:plain']->guarded);
    }

    public function testImportsAndFullyQualifiedGuards(): void
    {
        $s = self::extract(<<<'PHP'
            <?php
            namespace Lcobucci\JWT\Encoding;
            use const JSON_THROW_ON_ERROR;
            use function json_encode;
            if (!\function_exists(u::class)) {
                function u() {}
            }
            \defined('X') || \define('X', 1);
            PHP);
        self::assertArrayNotHasKey('constant:Lcobucci\\JWT\\Encoding\\JSON_THROW_ON_ERROR', $s);
        self::assertArrayNotHasKey('function:lcobucci\\jwt\\encoding\\json_encode', $s);
        self::assertTrue($s['function:lcobucci\\jwt\\encoding\\u']->guarded);
        self::assertTrue($s['constant:X']->guarded);
    }

    public function testSeverities(): void
    {
        $older = new SymbolSet('wordpress');
        $newer = new SymbolSet('laravel');
        $older->add(new Symbol(Symbol::FUNCTION, '__', 'wp-includes/l10n.php', 10, false));
        $newer->add(new Symbol(Symbol::FUNCTION, '__', 'Illuminate/Foundation/helpers.php', 20, true));
        $older->add(new Symbol(Symbol::FUNCTION, 'mb_substr', 'wp-includes/compat.php', 1, true));
        $newer->add(new Symbol(Symbol::FUNCTION, 'mb_substr', 'symfony/polyfill-mbstring/bootstrap.php', 1, true));
        $older->add(new Symbol(Symbol::CLASS_LIKE, 'Requests', 'a.php', 1, false));
        $newer->add(new Symbol(Symbol::CLASS_LIKE, 'requests', 'b.php', 1, false));
        $older->add(new Symbol(Symbol::FUNCTION, 'only_wp', 'a.php', 1, false));

        $report = (new CollisionScanner())->compare($older, $newer);
        self::assertTrue($report->hasClash());
        self::assertSame('laravel', $report->proxyCandidate());
        self::assertSame([Collision::FATAL => 1, Collision::SHADOW => 1, Collision::BUNDLED => 0, Collision::BENIGN => 1], $report->counts());
        self::assertSame(Collision::FATAL, $report->collisions[0]->severity, 'fatal sorts first');
    }

    public function testNoClash(): void
    {
        $a = new SymbolSet('legacy');
        $b = new SymbolSet('wordpress');
        $a->add(new Symbol(Symbol::CLASS_LIKE, 'eZINI', 'lib/ezutils/classes/ezini.php', 1, false));
        $b->add(new Symbol(Symbol::CLASS_LIKE, 'WP_Query', 'wp-includes/class-wp-query.php', 1, false));
        $report = (new CollisionScanner())->compare($a, $b);
        self::assertFalse($report->hasClash());
        self::assertNull($report->proxyCandidate());
    }

    public function testTreeScanAndJsonRoundTrip(): void
    {
        $set = (new TreeScanner())->scan('fixture', [__DIR__ . '/../../Fixtures/scanner']);
        self::assertGreaterThan(0, $set->files());
        self::assertNotNull($set->get('function:fixture_helper'));
        self::assertNull($set->get('function:ignored_in_tests_dir'), 'tests directories are skipped');
        $copy = SymbolSet::fromJson($set->toJson());
        self::assertEquals($set->all(), $copy->all());
    }

    public function testNonWebFilesAreSkippedByDefaultList(): void
    {
        $root = __DIR__ . '/../../Fixtures/scanner';
        $all = (new TreeScanner())->scan('legacy', [$root]);
        self::assertNotNull($all->get('function:abort'));
        $web = (new TreeScanner(TreeScanner::DEFAULT_EXCLUDES, \Exponential\MultiKernel\Scanner\NonWebFiles::patterns('legacy')))->scan('legacy', [$root]);
        self::assertNull($web->get('function:abort'), 'bin/* never loads in a web request');
        self::assertSame(1, $web->skipped());
        self::assertNotNull($web->get('function:fixture_helper'));
        self::assertSame(1, SymbolSet::fromJson($web->toJson())->skipped());
    }

    public function testNonWebPatterns(): void
    {
        $p = \Exponential\MultiKernel\Scanner\NonWebFiles::patterns('wordpress');
        self::assertTrue(\Exponential\MultiKernel\Scanner\NonWebFiles::matches($p, 'wp-admin/includes/noop.php'));
        self::assertFalse(\Exponential\MultiKernel\Scanner\NonWebFiles::matches($p, 'wp-includes/l10n.php'));
        self::assertTrue(\Exponential\MultiKernel\Scanner\NonWebFiles::matches(\Exponential\MultiKernel\Scanner\NonWebFiles::patterns('legacy'), 'kernel/private/classes/commands/dfscleanup.php'));
        self::assertSame([], \Exponential\MultiKernel\Scanner\NonWebFiles::patterns(null));
    }

    public function testBundledLibraryClassesAreNotAClash(): void
    {
        $root = sys_get_temp_dir() . '/mkb-bundled-' . bin2hex(random_bytes(4));
        mkdir($root . '/ThirdParty/PSR/Log', 0777, true);
        file_put_contents($root . '/ThirdParty/PSR/Log/LoggerInterface.php', "<?php\nnamespace Psr\\Log;\ninterface LoggerInterface {}\n");
        file_put_contents($root . '/ThirdParty/helpers.php', "<?php\nfunction dd() {}\n");
        $ci = (new TreeScanner(TreeScanner::DEFAULT_EXCLUDES, [], \Exponential\MultiKernel\Scanner\BundledLibraries::patterns('codeigniter')))->scan('codeigniter', [$root]);
        self::assertTrue($ci->get('class:psr\\log\\loggerinterface')->bundled);
        self::assertFalse($ci->get('function:dd')->bundled, 'functions load eagerly; they are never "bundled"');

        $platform = new SymbolSet('dxp');
        $platform->add(new Symbol(Symbol::CLASS_LIKE, 'Psr\\Log\\LoggerInterface', 'psr/log/src/LoggerInterface.php', 20, false));
        $report = (new CollisionScanner())->compare($platform, $ci);
        self::assertSame(Collision::BUNDLED, $report->collisions[0]->severity);
        self::assertFalse($report->hasClash());
        self::assertTrue(SymbolSet::fromJson($ci->toJson())->get('class:psr\\log\\loggerinterface')->bundled);
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }

    public function testBundledComposerTreeKnowsItsEagerFiles(): void
    {
        $root = sys_get_temp_dir() . '/mkb-joomla-' . bin2hex(random_bytes(4));
        $vendor = $root . '/libraries/vendor';
        mkdir($vendor . '/composer', 0777, true);
        mkdir($vendor . '/symfony/var-dumper/Dumper', 0777, true);
        mkdir($vendor . '/symfony/string/Resources', 0777, true);
        file_put_contents($vendor . '/composer/autoload_files.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn ['x' => \$vendorDir . '/symfony/string/Resources/functions.php'];\n");
        file_put_contents($vendor . '/symfony/var-dumper/Dumper/HtmlDumper.php', "<?php\nnamespace Symfony\\Component\\VarDumper\\Dumper;\nclass HtmlDumper {}\nfunction esc() {}\n");
        file_put_contents($vendor . '/symfony/string/Resources/functions.php', "<?php\nnamespace Symfony\\Component\\String;\nfunction u() {}\n");
        $set = (new TreeScanner(TreeScanner::DEFAULT_EXCLUDES, [], \Exponential\MultiKernel\Scanner\BundledLibraries::patterns('joomla')))->scan('joomla', [$root]);
        self::assertTrue($set->get('function:symfony\\component\\vardumper\\dumper\\esc')->bundled, 'loads only with its class');
        self::assertFalse($set->get('function:symfony\\component\\string\\u')->bundled, 'an eager Composer file');
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }
}
