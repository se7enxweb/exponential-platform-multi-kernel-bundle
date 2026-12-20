<?php

/**
 * WP0 runtime gate "laravel-shared-deps", 6.x line: Laravel 13 in-process next to the DXP 6.x kernel.
 * Run from the DXP project root: php gate.php <laravel app dir>
 * Prints one PASS/FAIL line per check.
 */

use App\Kernel;
use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\Dotenv\Dotenv;

$loader = require getcwd() . '/vendor/autoload.php';
if (getenv('MKB_BUNDLE')) {
    // A line where the bundle is not installed (5.x): load its runtime classes from a checkout.
    $loader->addPsr4('Exponential\\MultiKernel\\', rtrim((string) getenv('MKB_BUNDLE'), '/') . '/src/', true);
}
(new Dotenv())->bootEnv(getcwd() . '/.env');
$appDir = realpath($argv[1]);
foreach (['storage/framework/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/logs', 'bootstrap/cache'] as $d) {
    @mkdir($appDir . '/' . $d, 0775, true);
}

$results = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = $ok;
    printf("%s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, '' !== $detail ? ': ' . $detail : '');
};

$dxp = new Kernel($_SERVER['APP_ENV'] ?? 'prod', false);
$dxp->boot();
$check('DXP kernel boots (Synergy ' . Symfony\Component\HttpKernel\Kernel::VERSION . ')', null !== $dxp->getContainer()->get('event_dispatcher'));
$before = GlobalState::capture()->fingerprint();

$guard = new StateGuard($appDir, static function () use ($appDir): void {
    $_SERVER['APP_KEY'] = $_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('k', 32));
    $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'production';
    $_SERVER['SESSION_DRIVER'] = $_ENV['SESSION_DRIVER'] = 'file';
    $_SERVER['CACHE_STORE'] = $_ENV['CACHE_STORE'] = 'file';
    $_SERVER['LOG_CHANNEL'] = $_ENV['LOG_CHANNEL'] = 'single';
});

$app = null;
$run = static function (string $uri) use (&$app, $appDir): array {
    $app ??= require $appDir . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = Illuminate\Http\Request::create($uri, 'GET');
    $t = hrtime(true);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), (string) $response->getContent(), (hrtime(true) - $t) / 1e6, $response->headers->all()];
};

[$s1, $b1, $ms1, $h1] = $guard->run(static fn () => $run('/lv/hello'));
$check('Laravel request in-process', 200 === $s1 && str_contains($b1, 'Hello from Laravel '), sprintf('%d, %.1f ms, "%s"', $s1, $ms1, substr($b1, 0, 60)));
$check('Laravel cookies are its own', isset($h1['set-cookie']) && str_contains(implode(' ', $h1['set-cookie']), 'laravel_session'), implode(' | ', array_map(static fn ($c) => explode(';', $c)[0] !== '' ? explode('=', $c)[0] : $c, $h1['set-cookie'] ?? [])));
$check('platform state restored after Laravel', $before === GlobalState::capture()->fingerprint());

[$s2, $b2, $ms2] = $guard->run(static fn () => $run('/lv/json'));
$json = json_decode($b2, true);
$check('second Laravel request on the same app', 200 === $s2, sprintf('%.1f ms', $ms2));
$check('__() is Laravel\'s helper', is_array($json) && str_contains((string) $json['helper'], 'Illuminate'), (string) ($json['helper'] ?? $b2));

[$s3, $b3] = $guard->run(static fn () => $run('/lv/fail'));
$check('a Laravel exception stays a Laravel 500', 500 === $s3);
$check('platform state restored after the failure', $before === GlobalState::capture()->fingerprint());

$check('DXP kernel still usable', null !== $dxp->getContainer()->get('event_dispatcher'));
$check('one Symfony copy (http-kernel from Synergy)', str_contains((string) (new ReflectionClass(Symfony\Component\HttpKernel\Kernel::class))->getFileName(), 'synergy'));

// Laravel registers a shutdown function that would handle the platform's own fatal errors.
$flushed = false;
if (method_exists(Illuminate\Foundation\Bootstrap\HandleExceptions::class, 'flushState')) {
    Illuminate\Foundation\Bootstrap\HandleExceptions::flushState();
    $flushed = true;
}
$check('Laravel exception bootstrapper can be detached (flushState)', $flushed);

printf("%s: %d of %d checks passed\n", in_array(false, $results, true) ? 'GATE FAILED' : 'GATE PASSED', count(array_filter($results)), count($results));
