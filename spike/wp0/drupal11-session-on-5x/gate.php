<?php

/**
 * WP0 runtime gate "drupal-session", 5.x line (Synergy 7.4): Drupal 11 in-process next to a platform
 * session held by Synergy's NativeSessionStorage, the storage the platform uses.
 *
 * Run from the Drupal project root (composer project with drupal/core 11 + se7enxweb/synergy 7.4 +
 * the bundle autoloadable): php gate.php <naive|switch> <bundle dir>
 *   naive   Drupal runs while the platform session is open (what happens without isolation)
 *   switch  the bundle's NativeSessionSwitch closes and reopens the platform session around Drupal
 */

use Drupal\Core\DrupalKernel;
use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\Runtime\NativeSessionSwitch;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;

$mode = $argv[1] ?? 'switch';
$autoloader = require getcwd() . '/vendor/autoload.php';
$autoloader->addPsr4('Exponential\\MultiKernel\\', rtrim($argv[2], '/') . '/src/');

$results = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$results): void {
    $results[] = $ok;
    printf("%s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, '' !== $detail ? ': ' . $detail : '');
};

// The platform's session, as Synergy's HttpFoundation opens it.
$dir = sys_get_temp_dir() . '/mkb-platform-sessions';
@mkdir($dir);
$handler = new NativeFileSessionHandler($dir);
$storage = new NativeSessionStorage(['name' => 'eZSESSID', 'use_cookies' => 0, 'cache_limiter' => ''], $handler);
$platform = new Session($storage);
$platform->setId('platformsess' . bin2hex(random_bytes(6)));
$platform->start();
$platform->set('platform_user', 14);
$platformId = $platform->getId();
$check('platform session open (Synergy ' . Symfony\Component\HttpKernel\Kernel::VERSION . ')', \PHP_SESSION_ACTIVE === session_status(), $platformId);
$before = GlobalState::capture();

$web = getcwd() . '/web';
$guard = new StateGuard($web);
$switch = new NativeSessionSwitch(static function () use ($storage): void {
    $storage->setSaveHandler($storage->getSaveHandler());
});

$drupal = static function () use ($autoloader): array {
    $request = Request::create('http://wp0.local/user/login');
    $kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
    $response = $kernel->handle($request);
    $session = \Drupal::request()->getSession();
    $session->set('mkb_gate', 'drupal-data');
    $session->save();
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), session_name(), $session->getId(), str_contains((string) $response->getContent(), 'Log in')];
};

try {
    [$status, $name, $drupalId, $form] = $guard->run('naive' === $mode ? $drupal : static fn () => $switch->around($drupal));
    $check('Drupal 11 /user/login in-process', 200 === $status && $form, (string) $status);
    $check('Drupal used its own session name', 'eZSESSID' !== $name, $name);
    $check('Drupal session id differs from the platform\'s', '' !== $drupalId && $drupalId !== $platformId, $drupalId);
} catch (\Throwable $e) {
    $check('Drupal 11 request in-process', false, get_class($e) . ': ' . $e->getMessage());
}

$check('platform session still open', \PHP_SESSION_ACTIVE === session_status());
$check('platform session name and id unchanged', 'eZSESSID' === session_name() && $platformId === session_id(), session_name() . ' ' . session_id());
$platform->save();
$raw = (string) @file_get_contents($dir . '/sess_' . $platformId);
$check('platform session data intact and stored', str_contains($raw, 'platform_user') && !str_contains($raw, 'mkb_gate'), strlen($raw) . ' bytes');
$check('platform state restored', [] === array_diff($before->diff(GlobalState::capture()), ['sessionSet', 'session']), implode(' ', $before->diff(GlobalState::capture())));

printf("%s (%s): %d of %d checks passed\n", in_array(false, $results, true) ? 'GATE FAILED' : 'GATE PASSED', $mode, count(array_filter($results)), count($results));
