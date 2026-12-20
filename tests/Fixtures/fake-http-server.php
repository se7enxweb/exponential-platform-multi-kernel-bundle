<?php

/**
 * A minimal HTTP/1.1 upstream for transport tests. It keeps connections alive and answers:
 *   /echo     JSON with method, target, headers, body and the connection number
 *   /chunked  a chunked body
 *   /close    Connection: close and a body without length
 *   /slow     after 2 s
 *   /stop     exits
 */

declare(strict_types=1);

$server = stream_socket_server($argv[1], $errno, $errstr);
if (false === $server) {
    fwrite(STDERR, "cannot listen: $errstr\n");
    exit(1);
}
fwrite(STDOUT, "ready\n");
$clients = [];
$connections = 0;
$buffers = [];
while (true) {
    $read = array_merge([$server], $clients);
    $w = $e = null;
    if (false === @stream_select($read, $w, $e, 30)) {
        break;
    }
    if ([] === $read) {
        break;
    }
    foreach ($read as $s) {
        if ($s === $server) {
            $c = @stream_socket_accept($server, 0);
            if ($c) {
                ++$connections;
                $id = (int) $c;
                $clients[$id] = $c;
                $buffers[$id] = ['data' => '', 'n' => $connections];
            }
            continue;
        }
        $id = (int) $s;
        $chunk = fread($s, 65536);
        if (false === $chunk || ('' === $chunk && feof($s))) {
            fclose($s);
            unset($clients[$id], $buffers[$id]);
            continue;
        }
        $buffers[$id]['data'] .= $chunk;
        $data = $buffers[$id]['data'];
        $end = strpos($data, "\r\n\r\n");
        if (false === $end) {
            continue;
        }
        $head = (string) substr($data, 0, $end);
        $lines = explode("\r\n", $head);
        [$method, $target] = explode(' ', array_shift($lines));
        $headers = [];
        foreach ($lines as $l) {
            [$k, $v] = explode(':', $l, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
        $len = (int) ($headers['content-length'] ?? 0);
        if (strlen($data) < $end + 4 + $len) {
            continue;
        }
        $body = (string) substr($data, $end + 4, $len);
        $buffers[$id]['data'] = (string) substr($data, $end + 4 + $len);
        $path = parse_url($target, PHP_URL_PATH);
        if ('/slow' === $path) {
            sleep(2);
        }
        if ('/chunked' === $path) {
            @fwrite($s, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Type: text/plain\r\n\r\n5\r\nhello\r\n7\r\n, world\r\n0\r\n\r\n");
            continue;
        }
        if ('/close' === $path) {
            @fwrite($s, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nuntil close");
            fclose($s);
            unset($clients[$id], $buffers[$id]);
            continue;
        }
        $json = json_encode(['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body, 'connection' => $buffers[$id]['n']]);
        @fwrite($s, "HTTP/1.1 " . ('/missing' === $path ? '404 Not Found' : '200 OK') . "\r\nContent-Type: application/json\r\nSet-Cookie: a=1; path=/\r\nSet-Cookie: b=2; path=/\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json);
        if ('/stop' === $path) {
            exit(0);
        }
    }
}
