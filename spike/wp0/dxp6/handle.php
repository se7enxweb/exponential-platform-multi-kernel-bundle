<?php

/**
 * WP0: sends one request through the DXP 6.x kernel from the CLI and prints status, timing and
 * the exception chain if any. Usage (in the DXP project): php handle.php <url> [n]
 */

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require getcwd() . '/vendor/autoload.php';
(new Dotenv())->bootEnv(getcwd() . '/.env');

$url = $argv[1] ?? 'http://127.0.0.1:8099/blog/';
$kernel = new Kernel($_SERVER['APP_ENV'] ?? 'prod', (bool) ($_SERVER['APP_DEBUG'] ?? false));
$kernel->boot();
$kernel->getContainer()->set('test.mkb.catch', null);

// As the web server hands it over: through public/index.php (older lines reject anything else).
$request = Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => getcwd() . '/public/index.php', 'PHP_SELF' => '/index.php']);
$start = hrtime(true);
try {
    $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST, false);
    printf("%d %d bytes %.1f ms\n", $response->getStatusCode(), strlen((string) $response->getContent()), (hrtime(true) - $start) / 1e6);
    if (preg_match('#<title>([^<]*)#', (string) $response->getContent(), $m)) {
        echo 'title: ', $m[1], "\n";
    }
    if (str_contains((string) $response->headers->get('content-type'), 'json')) {
        echo 'body: ', substr((string) $response->getContent(), 0, 300), "\n";
    }
    foreach (['location', 'x-request-id', 'content-type'] as $h) {
        if ($response->headers->has($h)) {
            echo $h, ': ', $response->headers->get($h), "\n";
        }
    }
} catch (\Throwable $e) {
    for (; $e; $e = $e->getPrevious()) {
        echo get_class($e), ': ', $e->getMessage(), ' at ', $e->getFile(), ':', $e->getLine(), "\n";
    }
}
