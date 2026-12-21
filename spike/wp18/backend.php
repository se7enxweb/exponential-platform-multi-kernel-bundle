<?php
// Backend for the WP18 Varnish check: every page carries the platform tag its proxied instance would.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Cache-Control: public, max-age=300');
header('xkey: ' . ('/blog/hello' === $path ? 'blog:post-1' : 'blog:other'));
echo 'page ', $path, ' rendered at ', microtime(true), "\n";
