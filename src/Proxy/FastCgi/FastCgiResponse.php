<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\FastCgi;

/** A parsed CGI response: status, headers (names kept, values as lists) and body. */
final class FastCgiResponse
{
    /**
     * @readonly
     */
    public int $status;
    /**
     * @var array<string, list<string>>
     *
     * @readonly
     */
    public array $headers;
    /**
     * @readonly
     */
    public string $body;
    /**
     * @readonly
     */
    public string $stderr = '';
    /**
     * @readonly
     */
    public int $appStatus = 0;

    /** @param array<string, list<string>> $headers keyed by lower-case name */
    public function __construct(int $status, array $headers, string $body, string $stderr = '', int $appStatus = 0)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
        $this->stderr = $stderr;
        $this->appStatus = $appStatus;
    }

    public static function fromCgiOutput(string $stdout, string $stderr = '', int $appStatus = 0): self
    {
        $split = strpos($stdout, "\r\n\r\n");
        $separatorLength = 4;
        if (false === $split) {
            $split = strpos($stdout, "\n\n");
            $separatorLength = 2;
        }
        if (false === $split) {
            return new self(502 === $appStatus ? 502 : 200, [], $stdout, $stderr, $appStatus);
        }
        $head = (string) substr($stdout, 0, $split);
        $body = (string) substr($stdout, $split + $separatorLength);

        $status = 200;
        $statusSeen = false;
        $headers = [];
        foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
            if ('' === $line || false === strpos($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            $value = trim($value);
            if ('status' === $name) {
                $status = (int) $value ?: 200;
                $statusSeen = true;
                continue;
            }
            $headers[$name][] = $value;
        }
        if (!$statusSeen && isset($headers['location'])) {
            // CGI: a Location without Status is a redirect (RFC 3875, 6.2.3/6.2.4 for absolute URLs).
            if (preg_match('#^https?://#i', $headers['location'][0])) {
                $status = 302;
            }
        }

        return new self($status, $headers, $body, $stderr, $appStatus);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }
}
