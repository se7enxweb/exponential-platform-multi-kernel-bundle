<?php

/**
 * WP0: one request through a 2.5 (AppKernel, Symfony 3.4) project from the CLI, as the web server
 * hands it over. Run from the project root with the instance's MKB_* variables in the environment:
 *   php handle.php <url>
 */

use Symfony\Component\HttpFoundation\Request;

require getcwd() . '/vendor/autoload.php';
if (!class_exists('AppKernel')) {
    require getcwd() . '/app/AppKernel.php';
}

$url = $argv[1] ?? 'http://127.0.0.1:8099/blog/';
$kernel = new AppKernel('prod', false);
$request = Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => getcwd() . '/web/index.php', 'PHP_SELF' => '/index.php']);
$start = microtime(true);
try {
    $response = $kernel->handle($request, \Symfony\Component\HttpKernel\HttpKernelInterface::MASTER_REQUEST, false);
    printf("%d %d bytes %.1f ms\n", $response->getStatusCode(), strlen((string) $response->getContent()), (microtime(true) - $start) * 1000);
    if (preg_match('#<title>([^<]*)#', (string) $response->getContent(), $m)) {
        echo 'title: ', $m[1], "\n";
    }
} catch (\Throwable $e) {
    for (; $e; $e = $e->getPrevious()) {
        echo get_class($e), ': ', $e->getMessage(), ' at ', $e->getFile(), ':', $e->getLine(), "\n";
    }
}
