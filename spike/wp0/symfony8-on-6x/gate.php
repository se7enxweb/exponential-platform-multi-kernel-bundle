<?php

/**
 * WP0 runtime gate "symfony-app-bundles", 6.x line: a Symfony 8 application kernel in-process next
 * to the DXP 6.x kernel. Run from the DXP project root: php gate.php <app dir>
 */

use App\Kernel;
use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

$loader = require getcwd() . '/vendor/autoload.php';
if (getenv('MKB_BUNDLE')) {
    // A line where the bundle is not installed (5.x): load its runtime classes from a checkout.
    $loader->addPsr4('Exponential\\MultiKernel\\', rtrim((string) getenv('MKB_BUNDLE'), '/') . '/src/', true);
}
(new Dotenv())->bootEnv(getcwd() . '/.env');
$appDir = realpath($argv[1]);
require $appDir . '/src/GateKernel.php';

$results = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = $ok;
    printf("%s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, '' !== $detail ? ': ' . $detail : '');
};

$dxp = new Kernel($_SERVER['APP_ENV'] ?? 'prod', false);
$dxp->boot();
$dxpContainer = $dxp->getContainer()::class;
$check('DXP kernel boots (Synergy ' . Symfony\Component\HttpKernel\Kernel::VERSION . ')', true, $dxpContainer);
$beforeState = GlobalState::capture();
$before = $beforeState->fingerprint();

$guard = new StateGuard($appDir);
$app = new MkbGateApp\GateKernel('prod', false);
$handle = static function (string $uri) use ($app): array {
    $t = hrtime(true);
    $request = Request::create($uri);
    $response = $app->handle($request);
    $app->terminate($request, $response);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true), (hrtime(true) - $t) / 1e6];
};

[$s1, $j1, $ms1] = $guard->run(static fn () => $handle('/sf/hello'));
$check('Symfony app request in-process', 200 === $s1 && 'symfony-8' === ($j1['app'] ?? null), sprintf('%d, %.1f ms, Symfony %s', $s1, $ms1, $j1['symfony'] ?? '?'));
$check('separate container classes', isset($j1['container']) && $j1['container'] !== $dxpContainer, ($j1['container'] ?? '?') . ' vs ' . $dxpContainer);
$check('same Symfony as the platform (Synergy)', ($j1['symfony'] ?? '') === Symfony\Component\HttpKernel\Kernel::VERSION && str_contains((string) (new ReflectionClass(Symfony\Component\HttpKernel\Kernel::class))->getFileName(), 'synergy'));
$check('platform state restored', $before === GlobalState::capture()->fingerprint());

[$s2, $j2, $ms2] = $guard->run(static fn () => $handle('/sf/hello'));
$check('second request on the same app kernel', 200 === $s2 && 2 === ($j2['count'] ?? 0), sprintf('%.1f ms, count %d', $ms2, $j2['count'] ?? 0));

[$s3] = $guard->run(static fn () => $handle('/sf/missing'));
$check('app 404 stays the app\'s', 404 === $s3);

// The reset a persistent worker needs: shut the app kernel down and boot it again.
$guard->run(static fn () => $app->shutdown()); // foreign kernel operations always run inside the guard
[$s4, $j4] = $guard->run(static fn () => $handle('/sf/hello'));
$check('app kernel shutdown and reboot gives a fresh container', 200 === $s4 && 1 === ($j4['count'] ?? 0));
$check('DXP kernel still usable', null !== $dxp->getContainer()->get('event_dispatcher'));
$check('platform state restored at the end', $before === GlobalState::capture()->fingerprint(), implode(' ', $beforeState->diff(GlobalState::capture())));

printf("%s: %d of %d checks passed\n", in_array(false, $results, true) ? 'GATE FAILED' : 'GATE PASSED', count(array_filter($results)), count($results));
