<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\FastCgi;

use Exponential\MultiKernel\Proxy\UpstreamException;

/**
 * A FastCGI responder client: one request per connection, Unix socket or TCP.
 *
 * Addresses: "unix:///run/php-fpm/exp-mk-site-blog.sock", "/run/php-fpm/x.sock" or "tcp://127.0.0.1:9000".
 */
final class Client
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
     * @readonly
     */
    private int $maxResponseBytes = 64 * 1024 * 1024;
    private int $nextRequestId = 1;

    public function __construct(string $address, int $connectTimeoutMs = 1000, int $readTimeoutMs = 15000, int $maxResponseBytes = 64 * 1024 * 1024)
    {
        $this->address = $address;
        $this->connectTimeoutMs = $connectTimeoutMs;
        $this->readTimeoutMs = $readTimeoutMs;
        $this->maxResponseBytes = $maxResponseBytes;
    }

    /**
     * @param array<string, string> $params CGI parameters
     */
    public function request(array $params, string $body = ''): FastCgiResponse
    {
        $socket = $this->connect();
        try {
            $id = $this->nextRequestId;
            $this->nextRequestId = $this->nextRequestId >= 65535 ? 1 : $this->nextRequestId + 1;

            $params['CONTENT_LENGTH'] = (string) \strlen($body);
            $payload = Protocol::beginRequest($id)
                . Protocol::stream(Protocol::PARAMS, $id, Protocol::encodeParams($params))
                . Protocol::stream(Protocol::STDIN, $id, $body);
            $this->write($socket, $payload);

            return $this->read($socket, $id);
        } finally {
            fclose($socket);
        }
    }

    /** @return resource */
    private function connect()
    {
        $address = $this->address;
        if (0 === strncmp($address, '/', strlen('/'))) {
            $address = 'unix://' . $address;
        }
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($address, $errno, $errstr, $this->connectTimeoutMs / 1000, STREAM_CLIENT_CONNECT);
        if (false === $socket) {
            throw new FastCgiException(sprintf('Cannot connect to FastCGI upstream %s: %s', $this->address, $errstr ?: 'unknown error'), UpstreamException::CONNECT);
        }
        stream_set_timeout($socket, intdiv($this->readTimeoutMs, 1000), ($this->readTimeoutMs % 1000) * 1000);

        return $socket;
    }

    /** @param resource $socket */
    private function write($socket, string $data): void
    {
        $length = \strlen($data);
        $written = 0;
        while ($written < $length) {
            $n = @fwrite($socket, (string) substr($data, $written, 65536));
            if (false === $n || 0 === $n) {
                $meta = stream_get_meta_data($socket);
                throw new FastCgiException(
                    sprintf('Writing to FastCGI upstream %s failed.', $this->address),
                    $meta['timed_out'] ? UpstreamException::TIMEOUT : UpstreamException::PROTOCOL,
                );
            }
            $written += $n;
        }
    }

    /** @param resource $socket */
    private function read($socket, int $id): FastCgiResponse
    {
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->readTimeoutMs / 1000;
        while (true) {
            $header = Protocol::decodeHeader($this->readExactly($socket, Protocol::HEADER_LENGTH, $deadline));
            $content = $header['contentLength'] > 0 ? $this->readExactly($socket, $header['contentLength'], $deadline) : '';
            if ($header['paddingLength'] > 0) {
                $this->readExactly($socket, $header['paddingLength'], $deadline);
            }
            if ($header['requestId'] !== $id) {
                continue;
            }
            switch ($header['type']) {
                case Protocol::STDOUT:
                    $stdout .= $content;
                    if (\strlen($stdout) > $this->maxResponseBytes) {
                        throw new FastCgiException(sprintf('FastCGI response from %s is larger than %d bytes.', $this->address, $this->maxResponseBytes));
                    }
                    break;
                case Protocol::STDERR:
                    $stderr .= $content;
                    break;
                case Protocol::END_REQUEST:
                    $end = unpack('NappStatus/CprotocolStatus', $content);
                    if (false === $end) {
                        throw new FastCgiException(sprintf('FastCGI upstream %s sent a malformed end of request.', $this->address), UpstreamException::PROTOCOL);
                    }
                    if (Protocol::REQUEST_COMPLETE !== $end['protocolStatus']) {
                        throw new FastCgiException(
                            sprintf('FastCGI upstream %s refused the request (protocol status %d).', $this->address, $end['protocolStatus']),
                            Protocol::OVERLOADED === $end['protocolStatus'] ? UpstreamException::OVERLOADED : UpstreamException::PROTOCOL,
                        );
                    }

                    return FastCgiResponse::fromCgiOutput($stdout, $stderr, $end['appStatus']);
                default:
                    break;
            }
        }
    }

    /** @param resource $socket */
    private function readExactly($socket, int $length, float $deadline): string
    {
        $data = '';
        while (\strlen($data) < $length) {
            if (microtime(true) > $deadline) {
                throw new FastCgiException(sprintf('FastCGI upstream %s did not answer within %d ms.', $this->address, $this->readTimeoutMs), UpstreamException::TIMEOUT);
            }
            $chunk = fread($socket, max(1, $length - \strlen($data)));
            if (false === $chunk || '' === $chunk) {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out']) {
                    throw new FastCgiException(sprintf('FastCGI upstream %s did not answer within %d ms.', $this->address, $this->readTimeoutMs), UpstreamException::TIMEOUT);
                }
                if ($meta['eof'] || feof($socket)) {
                    throw new FastCgiException(sprintf('FastCGI upstream %s closed the connection mid-response.', $this->address));
                }
                continue;
            }
            $data .= $chunk;
        }

        return $data;
    }
}
