<?php
// The minimal HTTP application for the generic profile's conformance suite (MKB-R31): a front
// page with a cookie, a redirect, a form, and 404 for everything else. Run with `php -S`.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Cache-Tag: generic-front');
switch ($path) {
    case '/':
        setcookie('app_session', 'abc', ['path' => '/', 'httponly' => true]);
        echo "<html><body><h1>Generic app</h1></body></html>\n";
        break;
    case '/old':
        header('Location: /', true, 301);
        break;
    default:
        http_response_code(404);
        echo "not found\n";
}
