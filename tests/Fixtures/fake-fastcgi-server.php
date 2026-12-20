<?php

/**
 * A minimal FastCGI responder for transport tests: it accepts connections on the socket given as
 * the first argument and answers each request with its CGI params and stdin as JSON. Special
 * REQUEST_URI values: "/slow" sleeps 2 s, "/close" drops the connection, "/stop" exits.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Exponential\MultiKernel\Proxy\FastCgi\Protocol;

$address = $argv[1];
$server = stream_socket_server($address, $errno, $errstr);
if (false === $server) {
    fwrite(STDERR, "cannot listen on $address: $errstr\n");
    exit(1);
}
fwrite(STDOUT, "ready\n");

while ($conn = @stream_socket_accept($server, 30)) {
    $params = '';
    $stdin = '';
    $id = 1;
    while (true) {
        $header = fread($conn, 8);
        if (8 !== strlen((string) $header)) {
            break;
        }
        $h = Protocol::decodeHeader($header);
        $content = $h['contentLength'] > 0 ? stream_get_contents($conn, $h['contentLength']) : '';
        if ($h['paddingLength'] > 0) {
            stream_get_contents($conn, $h['paddingLength']);
        }
        $id = $h['requestId'];
        if (Protocol::PARAMS === $h['type']) {
            $params .= $content;
        }
        if (Protocol::STDIN === $h['type']) {
            if ('' === $content) {
                break;
            }
            $stdin .= $content;
        }
    }
    $p = Protocol::decodeParams($params);
    $uri = $p['REQUEST_URI'] ?? '/';
    if ('/close' === $uri) {
        fclose($conn);
        continue;
    }
    if ('/slow' === $uri) {
        sleep(2);
    }
    $body = json_encode(['params' => $p, 'stdin' => $stdin]);
    $status = '/missing' === $uri ? "Status: 404 Not Found\r\n" : '';
    $out = $status . "Content-Type: application/json\r\nSet-Cookie: a=1; path=/\r\nSet-Cookie: b=2; path=/\r\nX-Test: yes\r\n\r\n" . $body;
    $records = '';
    foreach (str_split($out, 8000) as $chunk) {
        $records .= Protocol::record(Protocol::STDOUT, $id, $chunk);
    }
    $records .= Protocol::record(Protocol::STDOUT, $id);
    $records .= Protocol::record(Protocol::END_REQUEST, $id, pack('NCxxx', 0, Protocol::REQUEST_COMPLETE));
    @fwrite($conn, $records);
    @fclose($conn);
    if ('/stop' === $uri) {
        break;
    }
}
