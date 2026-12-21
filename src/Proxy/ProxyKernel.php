<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A kernel instance that lives in its own process (proxy mode). The platform stays the front door:
 * it decides the route, normalizes the forwarded headers, signs the identity, sends the request
 * over the transport and maps the answer back.
 */
final class ProxyKernel implements ForeignKernelInterface
{
    /**
     * @readonly
     */
    private string $name;
    /**
     * Set by the route (rewrite_body, MKB-R19): the upstream's URLs in a text body become public ones.
     *
     * @var string
     */
    public const ATTR_REWRITE_BODY = '_exp_mkb_rewrite_body';
    /**
     * @readonly
     */
    private string $kernelType;
    /**
     * @readonly
     */
    private TransportInterface $transport;
    /**
     * @readonly
     */
    private ForwardedHeaders $forwarded;
    /**
     * @readonly
     */
    private ResponseMapper $mapper;
    /**
     * @readonly
     */
    private CircuitBreaker $breaker;
    /**
     * @readonly
     */
    private ?AssertionSigner $signer = null;
    /**
     * @var \Closure(Request): Identity|null
     *
     * @readonly
     */
    private ?\Closure $identity = null;
    /**
     * @readonly
     */
    private ?string $mountPrefix = null;
    /**
     * @readonly
     */
    private bool $stripPrefix = false;
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $platformCookies = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'];
    /**
     * @var string
     */
    public const HEADER_IDENTITY = 'x-exp-kernel-identity';
    /**
     * @var string
     */
    public const HEADER_CHAIN = 'x-exp-kernel-chain';
    /**
     * @var string
     */
    public const ATTR_CORRELATION_ID = '_exp_mkb_correlation_id';
    /**
     * @var string
     */
    public const ATTR_SITEACCESS = '_exp_mkb_siteaccess';

    /**
     * @param list<string>                       $platformCookies cookie names (or "prefix*") never sent upstream
     * @param (\Closure(Request): Identity)|null $identity
     */
    public function __construct(string $name, string $kernelType, TransportInterface $transport, ForwardedHeaders $forwarded, ResponseMapper $mapper, CircuitBreaker $breaker, ?AssertionSigner $signer = null, ?\Closure $identity = null, ?string $mountPrefix = null, bool $stripPrefix = false, array $platformCookies = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'])
    {
        $this->name = $name;
        $this->kernelType = $kernelType;
        $this->transport = $transport;
        $this->forwarded = $forwarded;
        $this->mapper = $mapper;
        $this->breaker = $breaker;
        $this->signer = $signer;
        $this->identity = $identity;
        $this->mountPrefix = $mountPrefix;
        $this->stripPrefix = $stripPrefix;
        $this->platformCookies = $platformCookies;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKernelType(): string
    {
        return $this->kernelType;
    }

    public function getMode(): string
    {
        return KernelMode::Proxy;
    }

    /**
     * @return mixed
     */
    public function runInside(callable $callback)
    {
        throw new \LogicException(sprintf('Instance "%s" runs in proxy mode; code cannot run inside it. Use the facade or REST.', $this->name));
    }

    public function matches(Request $request): bool
    {
        return null === $this->mountPrefix || RoutePath::under($this->mountPrefix, $request->getPathInfo());
    }

    public function reset(): void
    {
    }

    /** The resolved public base URL this instance is served under. */
    public function publicBaseUrl(): string
    {
        return $this->mapper->publicBase();
    }

    public function breaker(): CircuitBreaker
    {
        return $this->breaker;
    }

    public function handle(Request $request): Response
    {
        if (!$this->breaker->allow()) {
            throw new UpstreamException(sprintf('The circuit breaker of "%s" is open.', $this->name), UpstreamException::CIRCUIT_OPEN);
        }

        $correlationId = (string) ($request->attributes->get(self::ATTR_CORRELATION_ID) ?? self::newCorrelationId());
        $request->attributes->set(self::ATTR_CORRELATION_ID, $correlationId);
        $siteaccess = $request->attributes->get(self::ATTR_SITEACCESS);

        $path = $request->getPathInfo();
        if ($this->stripPrefix && null !== $this->mountPrefix) {
            $path = substr($path, \strlen(rtrim($this->mountPrefix, '/'))) ?: '/';
        }
        $query = (string) $request->server->get('QUERY_STRING', '');
        $body = (string) $request->getContent();

        /** @var array<string, list<string|null>|string> $clientHeaders */
        $clientHeaders = $request->headers->all();
        unset($clientHeaders['cookie']);
        $headers = $this->forwarded->build(
            $clientHeaders,
            (string) $request->server->get('REMOTE_ADDR', '127.0.0.1'),
            $request->getScheme(),
            $request->getHost(),
            (int) $request->getPort(),
            $correlationId,
            \is_string($siteaccess) ? $siteaccess : null,
        );
        $cookie = $this->upstreamCookies($request);
        if ('' !== $cookie) {
            $headers['cookie'] = $cookie;
        }
        $chain = $request->headers->get(self::HEADER_CHAIN);
        $chain = \is_array($chain) ? ($chain[0] ?? null) : $chain;
        $headers[self::HEADER_CHAIN] = (null !== $chain && '' !== $chain ? $chain . ',' : '') . $this->name;

        $signer = $this->signer;
        if (null !== $signer) {
            $identity = null !== $this->identity ? ($this->identity)($request) : Identity::anonymous(\is_string($siteaccess) ? $siteaccess : null);
            $headers[self::HEADER_IDENTITY] = $signer->sign($identity, $this->name, $request->getMethod(), $path, $body, $correlationId);
        }

        $info = new ProxyRequestInfo(
            $request->getScheme(),
            $request->getHost(),
            (int) $request->getPort(),
            (string) $request->server->get('REMOTE_ADDR', '127.0.0.1'),
        );

        try {
            $result = $this->transport->send($request->getMethod(), $path, $query, $headers, $body, $info);
        } catch (UpstreamException $e) {
            $this->breaker->failure();
            throw $e;
        }

        if (\in_array($result['status'], [502, 503, 504], true)) {
            $this->breaker->failure();
        } else {
            $this->breaker->success();
        }
        // A fatal error or exit() under PHP-FPM leaves a 5xx with no body: the visitor gets the
        // platform's branded page with the correlation id instead of a blank page (MKB-R04).
        if ($result['status'] >= 500 && '' === trim($result['body'])) {
            throw new UpstreamException(sprintf('Upstream "%s" answered %d with an empty body (fatal error or exit).', $this->name, $result['status']), UpstreamException::FAILED);
        }

        $response = $this->mapper->map($result['status'], $result['headers'], $result['body']);
        $response->headers->set('x-request-id', $correlationId);
        if (true === $request->attributes->get(self::ATTR_REWRITE_BODY) && ResponseMapper::isRewritableText($response)) {
            $response->setContent($this->mapper->rewriteBody((string) $response->getContent()));
            $response->headers->set('x-exp-mkb-rewritten', 'body');
        }

        return $response;
    }

    /** Only the upstream's own cookies go upstream; platform session and login cookies never do (decision 51). */
    private function upstreamCookies(Request $request): string
    {
        // With prefixed cookie names (prefix_cookies), only this upstream's own cookies go up, with
        // the prefix taken off again: an upstream whose session cookie has a platform cookie's
        // name (another Exponential's eZSESSID) keeps its session through the proxy (MKB-R11, R20).
        $prefix = $this->mapper->cookiePrefix();
        $pairs = [];
        foreach ($request->cookies->all() as $name => $value) {
            $name = (string) $name;
            if (!\is_string($value)) {
                continue;
            }
            if (null !== $prefix) {
                if (0 !== strncmp($name, $prefix, strlen($prefix))) {
                    continue;
                }
                $name = (string) substr($name, \strlen($prefix));
            } elseif ($this->isPlatformCookie($name)) {
                continue;
            }
            $pairs[] = $name . '=' . rawurlencode($value);
        }

        return implode('; ', $pairs);
    }

    private function isPlatformCookie(string $name): bool
    {
        foreach ($this->platformCookies as $pattern) {
            if (0 === substr_compare($pattern, '*', -strlen('*')) ? 0 === strncmp($name, (string) substr($pattern, 0, -1), strlen((string) substr($pattern, 0, -1))) : $name === $pattern) {
                return true;
            }
        }

        return false;
    }

    public static function newCorrelationId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
