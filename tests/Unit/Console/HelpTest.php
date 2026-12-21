<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Console;

use Exponential\MultiKernel\Console\Help;
use PHPUnit\Framework\TestCase;

/** Every exponential:kernel:* command has a --help text with examples and the exit codes. */
final class HelpTest extends TestCase
{
    public function testEveryCommandHasHelp(): void
    {
        $files = glob(__DIR__ . '/../../../src/Console/*Command.php') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            self::assertSame(1, preg_match("/setHelp\\(Help::text\\('([a-z:-]+)'\\)\\)/", $code, $m), basename($file) . ' sets no help text');
            $text = Help::text($m[1]);
            self::assertStringContainsString('%command.full_name%', $text, $m[1] . ' has no example');
            self::assertStringContainsString('Exit codes:', $text);
        }
    }
}
