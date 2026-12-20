<?php

/**
 * The legacy adapter's runInside() against a real legacy kernel. Run from a project root that has
 * the legacy bridge and the bundle installed:
 *   php run-inside.php <2.5|3.3>
 * Boots the platform kernel (prod), takes the legacy bridge's `ezpublish_legacy.kernel` closure,
 * wraps it in the bundle's LegacyKernel exactly as the adapter pass does, and runs legacy code
 * through it. Prints PASS/FAIL per check.
 */

use Exponential\MultiKernel\Legacy\LegacyKernel;
use Exponential\MultiKernel\Runtime\GlobalState;
use Symfony\Component\HttpFoundation\Request;

$line = $argv[1] ?? '3.3';
require getcwd() . '/vendor/autoload.php';
if ('2.5' === $line) {
    if (!class_exists('AppKernel')) {
        require getcwd() . '/app/AppKernel.php';
    }
    $kernel = new AppKernel('prod', false);
} else {
    (new Symfony\Component\Dotenv\Dotenv())->bootEnv(getcwd() . '/.env');
    $kernel = new App\Kernel('prod', false);
}
$kernel->boot();
$container = $kernel->getContainer();

$results = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = $ok;
    printf("%s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, '' !== $detail ? ': ' . $detail : '');
};

// The legacy kernel's web handler wants a request on the stack, as in a web request.
$container->get('request_stack')->push(Request::create('http://localhost/'));

$check('legacy bridge kernel service present', $container->has('ezpublish_legacy.kernel'));
$legacy = new LegacyKernel($container->get('ezpublish_legacy.kernel'));
$cwd = getcwd();
$before = GlobalState::capture();
$values = $legacy->runInside(static function (): array {
    return [
        'cwd' => getcwd(),
        'class' => class_exists('eZINI', false) ? 'eZINI loaded' : (class_exists('eZINI') ? 'eZINI autoloaded' : 'no eZINI'),
        'charset' => eZINI::instance('i18n.ini')->variable('CharacterSettings', 'Charset'),
        'version' => class_exists('eZPublishSDK') ? eZPublishSDK::version() : '?',
    ];
});
$check('runInside() ran inside the legacy root', false !== strpos((string) $values['cwd'], 'ezpublish_legacy'), (string) $values['cwd']);
$check('legacy code and settings reachable', '' !== (string) $values['charset'], sprintf('%s, charset %s, legacy %s', $values['class'], $values['charset'], $values['version']));
$check('platform working directory back', getcwd() === $cwd, (string) getcwd());
$check('second call reuses the booted legacy kernel', 'again' === $legacy->runInside(static function (): string {
    return 'again';
}));
$diff = array_values(array_diff($before->diff(GlobalState::capture()), ['sessionSet', 'session']));
$check('platform state restored (the shared session aside)', [] === $diff, [] === $diff ? 'unchanged' : implode(' ', $diff));

printf("%s: %d of %d checks passed\n", in_array(false, $results, true) ? 'FAILED' : 'PASSED', count(array_filter($results)), count($results));
