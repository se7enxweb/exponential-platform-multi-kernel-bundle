<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\FastCgi;

use Exponential\MultiKernel\Proxy\ProxyRequestInfo;
use Exponential\MultiKernel\Proxy\TransportInterface;

/**
 * The default transport (decision 26): FastCGI to the instance's own PHP-FPM pool. The front
 * controller of the foreign kernel is the script; the request is described with CGI parameters.
 */
final class FastCgiTransport implements TransportInterface
{
    /**
     * @param array<string, string> $scripts more front controllers by path prefix, for kernels with
     *                                       several (Joomla: "/administrator" => "administrator/index.php");
     *                                       relative paths are under the document root
     */
    public function __construct(
        private readonly Client $client,
        private readonly string $scriptFilename,
        private readonly string $documentRoot,
        private readonly string $scriptName = '/index.php',
        private readonly array $scripts = [],
    ) {
    }

    /** @return array{string, string} script filename and script name for a request path */
    public function scriptFor(string $path): array
    {
        $best = null;
        foreach ($this->scripts as $prefix => $script) {
            $prefix = '/' . trim($prefix, '/');
            if (($path === $prefix || str_starts_with($path, $prefix . '/')) && (null === $best || \strlen($prefix) > \strlen($best))) {
                $best = $prefix;
            }
        }
        if (null === $best) {
            return [$this->scriptFilename, $this->scriptName];
        }
        $script = $this->scripts[ltrim($best, '/')] ?? $this->scripts[$best];
        $file = str_starts_with($script, '/') ? $script : rtrim($this->documentRoot, '/') . '/' . $script;

        return [$file, '/' . ltrim(substr($file, \strlen(rtrim($this->documentRoot, '/'))), '/')];
    }

    public function send(string $method, string $path, string $query, array $headers, string $body, ProxyRequestInfo $info): array
    {
        $response = $this->client->request($this->params($method, $path, $query, $headers, $info), $body);

        return ['status' => $response->status, 'headers' => $response->headers, 'body' => $response->body];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    public function params(string $method, string $path, string $query, array $headers, ProxyRequestInfo $info): array
    {
        [$scriptFilename, $scriptName] = $this->scriptFor($path);
        $params = [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_SOFTWARE' => 'Exponential-MKB',
            'SERVER_PROTOCOL' => $info->protocol,
            'SERVER_NAME' => $info->host,
            'SERVER_ADDR' => $info->serverAddr,
            'SERVER_PORT' => (string) $info->port,
            'REMOTE_ADDR' => $info->remoteAddr,
            'REQUEST_SCHEME' => $info->scheme,
            'REQUEST_METHOD' => strtoupper($method),
            'REQUEST_URI' => $path . ('' !== $query ? '?' . $query : ''),
            'QUERY_STRING' => $query,
            'DOCUMENT_ROOT' => $this->documentRoot,
            'SCRIPT_FILENAME' => $scriptFilename,
            'SCRIPT_NAME' => $scriptName,
            'PHP_SELF' => $scriptName,
            'DOCUMENT_URI' => $scriptName,
            'HTTP_HOST' => $info->host . (self::isDefaultPort($info->scheme, $info->port) ? '' : ':' . $info->port),
        ];
        if ('https' === $info->scheme) {
            $params['HTTPS'] = 'on';
        }
        foreach ($headers as $name => $value) {
            if ('content-type' === $name) {
                $params['CONTENT_TYPE'] = $value;
                continue;
            }
            if ('host' === $name || 'content-length' === $name) {
                continue;
            }
            // CGI cannot tell "a-b" from "a_b"; refuse underscores so no header can impersonate another.
            if (str_contains($name, '_')) {
                continue;
            }
            $params['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $params;
    }

    private static function isDefaultPort(string $scheme, int $port): bool
    {
        return ('https' === $scheme && 443 === $port) || ('http' === $scheme && 80 === $port);
    }
}
