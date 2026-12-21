<?php
// An upstream that answers with what it received (MKB-R17 traffic capture): method, path and every
// request header, as JSON.
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (0 === strpos($k, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
    }
}
header('Content-Type: application/json');
echo json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), 'headers' => $headers]);
