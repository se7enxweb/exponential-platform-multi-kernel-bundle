<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\Http;

use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\TransportInterface;
use Exponential\MultiKernel\Proxy\UpstreamException;

/**
 * Internal HTTP/1.1 transport (decision 26): to an upstream on loopback, the private network or a
 * Unix socket, for kernels on another host or container and for non-PHP upstreams. Connections are
 * kept alive and reused per address within the process.
 *
 * Addresses: "http://192.0.2.5:8080", "https://app.internal:8443", "unix:///run/app/http.sock".
 * For mTLS (decision 27), pass the client certificate, its key and the private CA in $tls.
 */
final class HttpTransport implements TransportInterface
{
    /**
     * @readonly
     */
    private string $address;
    /**
     * @readonly
     */
    private int $connectTimeoutMs = 1000;
    /**
     * @readonly
     */
    private int $readTimeoutMs = 15000;
    /**
     * @var array{cafile?: string, local_cert?: string, local_pk?: string, peer_name?: string}
     *
     * @readonly
     */
    private array $tls = [];
    /**
     * @readonly
     */
    private int $maxResponseBytes = 64 * 1024 * 1024;
    /**
     * @readonly
     */
    private bool $keepAlive = true;
    /** @var array<string, resource> idle keep-alive connections by address */
    private static array $idle = [];

    /**
     * @readonly
     */
    private string $socketAddress;
    /**
     * @readonly
     */
    private string $hostHeader;
    /**
     * @readonly
     */
    private bool $secure;
    /**
     * @readonly
     */
    private string $basePath;

    /**
     * @param array{cafile?: string, local_cert?: string, local_pk?: string, peer_name?: string} $tls
     */
    public function __construct(
        string $address,
        int $connectTimeoutMs = 1000,
        int $readTimeoutMs = 15000,
        array $tls = [],
        int $maxResponseBytes = 64 * 1024 * 1024,
        bool $keepAlive = true
    ) {
        $this->address = $address;
        $this->connectTimeoutMs = $connectTimeoutMs;
        $this->readTimeoutMs = $readTimeoutMs;
        $this->tls = $tls;
        $this->maxResponseBytes = $maxResponseBytes;
        $this->keepAlive = $keepAlive;
        if (0 === strncmp($address, 'unix://', strlen('unix://')) || 0 === strncmp($address, 'unix:', strlen('unix:'))) {
            $this->socketAddress = 'unix://' . preg_replace('#^unix:(//)?#', '', $address);
            $this->hostHeader = 'localhost';
            $this->secure = false;
            $this->basePath = '';

            return;
        }
        $parts = parse_url($address);
        if (false === $parts || !isset($parts['host']) || !\in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an http(s):// or unix: address.', $address));
        }
        $this->secure = 'https' === $parts['scheme'];
        $port = $parts['port'] ?? ($this->secure ? 443 : 80);
        $this->socketAddress = ($this->secure ? 'tls://' : 'tcp://') . $parts['host'] . ':' . $port;
        $this->hostHeader = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $this->basePath = rtrim($parts['path'] ?? '', '/');
    }

    public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array
    {
        $target = $this->basePath . $path . ('' !== $query ? '?' . $query : '');
        $lines = [sprintf('%s %s HTTP/1.1', strtoupper($method), $target)];
        // The upstream sees the public host; the address is only where the bytes go.
        $lines[] = 'Host: ' . ('' !== $info->host ? $info->host . (self::isDefaultPort($info->scheme, $info->port) ? '' : ':' . $info->port) : $this->hostHeader);
        foreach ($headers as $name => $value) {
            if (\in_array($name, ['host', 'content-length', 'connection', 'transfer-encoding'], true) || preg_match('/[\r\n]/', $name . $value)) {
                continue;
            }
            $lines[] = self::canonical($name) . ': ' . $value;
        }
        if ('' !== $body || \in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $lines[] = 'Content-Length: ' . \strlen($body);
        }
        $lines[] = 'Connection: ' . ($this->keepAlive ? 'keep-alive' : 'close');
        $request = implode("\r\n", $lines) . "\r\n\r\n" . $body;

        // A reused connection may have been closed by the upstream meanwhile: retry once on a fresh one,
        // but only for requests that are safe to send twice.
        $idempotent = \in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'], true);
        $reused = isset(self::$idle[$this->socketAddress]);
        $socket = $this->take();
        try {
            return $this->exchange($socket, $request, strtoupper($method));
        } catch (UpstreamException $e) {
            if ($reused && $idempotent && UpstreamException::TIMEOUT !== $e->kind) {
                return $this->exchange($this->connect(), $request, strtoupper($method));
            }
            throw $e;
        }
    }

    /**
     * @param resource $socket
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function exchange($socket, string $request, string $method): array
    {
        $deadline = microtime(true) + $this->readTimeoutMs / 1000;
        $this->write($socket, $request);

        $statusLine = $this->readLine($socket, $deadline);
        if (!preg_match('#^HTTP/1\.[01] (\d{3})#', $statusLine, $m)) {
            fclose($socket);
            throw new UpstreamException(sprintf('Upstream %s sent no HTTP status line.', $this->address));
        }
        $status = (int) $m[1];
        $headers = [];
        while ('' !== ($line = $this->readLine($socket, $deadline))) {
            if (false === strpos($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))][] = trim($value);
        }

        $body = '';
        $close = 'close' === strtolower($headers['connection'][0] ?? '') || 0 === strncmp($statusLine, 'HTTP/1.0', strlen('HTTP/1.0'));
        if ('HEAD' === $method || 204 === $status || 304 === $status || ($status >= 100 && $status < 200)) {
            // no body
        } elseif (false !== strpos(strtolower(implode(',', $headers['transfer-encoding'] ?? [])), 'chunked')) {
            while (true) {
                $size = hexdec(trim(explode(';', $this->readLine($socket, $deadline))[0]));
                if (0 === $size) {
                    while ('' !== $this->readLine($socket, $deadline)) {
                    }
                    break;
                }
                $body .= $this->read($socket, (int) $size, $deadline);
                $this->readLine($socket, $deadline);
                $this->guardSize($body);
            }
            unset($headers['transfer-encoding']);
        } elseif (isset($headers['content-length'])) {
            $body = $this->read($socket, (int) $headers['content-length'][0], $deadline);
        } else {
            while (!feof($socket)) {
                $body .= $this->read($socket, 8192, $deadline, true);
                $this->guardSize($body);
            }
            $close = true;
        }

        if ($close || !$this->keepAlive) {
            fclose($socket);
        } else {
            self::$idle[$this->socketAddress] = $socket;
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /** @return resource */
    private function take()
    {
        if (isset(self::$idle[$this->socketAddress])) {
            $socket = self::$idle[$this->socketAddress];
            unset(self::$idle[$this->socketAddress]);
            if (\is_resource($socket) && !feof($socket)) {
                return $socket;
            }
        }

        return $this->connect();
    }

    /** @return resource */
    private function connect()
    {
        $context = stream_context_create(['ssl' => array_filter([
            'verify_peer' => true,
            'verify_peer_name' => true,
            'cafile' => $this->tls['cafile'] ?? null,
            'local_cert' => $this->tls['local_cert'] ?? null,
            'local_pk' => $this->tls['local_pk'] ?? null,
            'peer_name' => $this->tls['peer_name'] ?? null,
        ], static fn ($v): bool => null !== $v)]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($this->socketAddress, $errno, $errstr, $this->connectTimeoutMs / 1000, STREAM_CLIENT_CONNECT, $context);
        if (false === $socket) {
            throw new UpstreamException(sprintf('Cannot connect to upstream %s: %s', $this->address, $errstr ?: 'unknown error'), UpstreamException::CONNECT);
        }
        stream_set_timeout($socket, intdiv($this->readTimeoutMs, 1000), ($this->readTimeoutMs % 1000) * 1000);

        return $socket;
    }

    /** @param resource $socket */
    private function write($socket, string $data): void
    {
        $written = 0;
        $length = \strlen($data);
        while ($written < $length) {
            $n = @fwrite($socket, (string) substr($data, $written, 65536));
            if (false === $n || 0 === $n) {
                @fclose($socket);
                throw new UpstreamException(sprintf('Writing to upstream %s failed.', $this->address));
            }
            $written += $n;
        }
    }

    /** @param resource $socket */
    private function readLine($socket, float $deadline): string
    {
        $line = '';
        while (0 !== substr_compare($line, "\n", -strlen("\n"))) {
            $this->checkDeadline($socket, $deadline);
            $chunk = fgets($socket, 8192);
            if (false === $chunk) {
                $this->failRead($socket);
            }
            $line .= $chunk;
            if (\strlen($line) > 65536) {
                @fclose($socket);
                throw new UpstreamException(sprintf('Upstream %s sent an over-long header line.', $this->address));
            }
        }

        return rtrim($line, "\r\n");
    }

    /** @param resource $socket */
    private function read($socket, int $length, float $deadline, bool $untilEof = false): string
    {
        $data = '';
        while (\strlen($data) < $length) {
            $this->checkDeadline($socket, $deadline);
            $chunk = fread($socket, max(1, $length - \strlen($data)));
            if (false === $chunk || '' === $chunk) {
                if (feof($socket) && $untilEof) {
                    return $data;
                }
                $this->failRead($socket);
            }
            $data .= $chunk;
            if ($untilEof) {
                return $data;
            }
        }

        return $data;
    }

    /** @param resource $socket */
    private function checkDeadline($socket, float $deadline): void
    {
        if (microtime(true) > $deadline) {
            @fclose($socket);
            throw new UpstreamException(sprintf('Upstream %s did not answer within %d ms.', $this->address, $this->readTimeoutMs), UpstreamException::TIMEOUT);
        }
    }

    /**
     * @param resource $socket
     *
     * @return never
     */
    private function failRead($socket)
    {
        $meta = stream_get_meta_data($socket);
        @fclose($socket);
        if ($meta['timed_out']) {
            throw new UpstreamException(sprintf('Upstream %s did not answer within %d ms.', $this->address, $this->readTimeoutMs), UpstreamException::TIMEOUT);
        }
        throw new UpstreamException(sprintf('Upstream %s closed the connection mid-response.', $this->address));
    }

    private function guardSize(string $body): void
    {
        if (\strlen($body) > $this->maxResponseBytes) {
            throw new UpstreamException(sprintf('Response from %s is larger than %d bytes.', $this->address, $this->maxResponseBytes));
        }
    }

    private static function canonical(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
    }

    private static function isDefaultPort(string $scheme, int $port): bool
    {
        return ('https' === $scheme && 443 === $port) || ('http' === $scheme && 80 === $port);
    }

    /** Closes every idle connection (process end, tests). */
    public static function closeIdle(): void
    {
        foreach (self::$idle as $socket) {
            @fclose($socket);
        }
        self::$idle = [];
    }
}
