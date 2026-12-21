<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\FastCgi\Client;
use Exponential\MultiKernel\Proxy\FastCgi\FastCgiTransport;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\Http\HttpTransport;

/** Builds the proxy instance of any kernel type from its configuration. */
final class ProxyKernelFactory implements KernelFactoryInterface
{
    /**
     * @readonly
     */
    private ForwardedHeaders $forwarded;
    /**
     * @var \Closure(\Symfony\Component\HttpFoundation\Request): \Exponential\MultiKernel\Identity\Identity|null
     *
     * @readonly
     */
    private ?\Closure $identity;

    /** @param (callable(\Symfony\Component\HttpFoundation\Request): \Exponential\MultiKernel\Identity\Identity)|null $identity the visitor's identity, e.g. PlatformIdentityProvider */
    public function __construct(
        ForwardedHeaders $forwarded,
        ?callable $identity = null
    ) {
        $this->forwarded = $forwarded;
        $this->identity = null === $identity ? null : \Closure::fromCallable($identity);
    }

    public function supports(string $kernelType, string $mode, array $config): bool
    {
        return KernelMode::Proxy === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $t = $config['transport'] ?? [];
        if (empty($t['address'])) {
            throw new \LogicException(sprintf('Instance "%s": transport.address is required.', $name));
        }
        if ('http' === ($t['type'] ?? 'fastcgi')) {
            $transport = new HttpTransport(
                (string) $t['address'],
                (int) ($t['connect_timeout_ms'] ?? 1000),
                (int) ($t['read_timeout_ms'] ?? 15000),
                (array) ($t['tls'] ?? []),
            );
        } else {
            if (empty($t['script_filename'])) {
                throw new \LogicException(sprintf('Instance "%s": transport.script_filename is required for FastCGI.', $name));
            }
            $transport = new FastCgiTransport(
                new Client((string) $t['address'], (int) ($t['connect_timeout_ms'] ?? 1000), (int) ($t['read_timeout_ms'] ?? 15000)),
                (string) $t['script_filename'],
                (string) ($config['root'] ?? \dirname((string) $t['script_filename'])),
                (string) ($t['script_name'] ?? '/index.php'),
                array_map('strval', (array) ($t['scripts'] ?? [])),
            );
        }

        $publicBase = (string) ($config['public_base_url'] ?? '');
        $mapper = new ResponseMapper($name, $publicBase, $config['upstream_base_urls'] ?? [], (bool) ($config['prefix_cookies'] ?? false), array_map('strval', (array) ($config['asset_prefixes'] ?? [])));

        $signer = null;
        $identity = $config['identity'] ?? [];
        if (($identity['mode'] ?? 'assertion') === 'assertion') {
            $keys = [];
            foreach ((array) ($identity['keys'] ?? []) as $id => $secret) {
                $raw = base64_decode((string) $secret, true);
                $keys[(string) $id] = false === $raw ? (string) $secret : $raw;
            }
            if ([] === $keys) {
                throw new \LogicException(sprintf('Instance "%s": identity mode "assertion" needs signing keys (identity.keys).', $name));
            }
            $signer = new AssertionSigner(new KeyRing($keys), (int) ($identity['ttl'] ?? 30));
        }

        $mount = null;
        if ('' !== $publicBase) {
            $path = (string) parse_url($publicBase, PHP_URL_PATH);
            $mount = '' === $path || '/' === $path ? null : rtrim($path, '/');
        }

        // MKB-R17: the instance's role map decides which roles the assertion carries.
        $identityOf = $this->identity;
        $roleMap = (array) ($identity['role_map'] ?? []);
        if (null !== $identityOf && [] !== $roleMap) {
            $map = new \Exponential\MultiKernel\Identity\RoleMap($roleMap);
            $inner = $identityOf;
            $identityOf = static fn (\Symfony\Component\HttpFoundation\Request $request): \Exponential\MultiKernel\Identity\Identity => $map->identity($inner($request));
        }

        return new ProxyKernel(
            $name,
            (string) $config['kernel'],
            $transport,
            $this->forwarded,
            $mapper,
            CircuitBreaker::fromSpec((string) ($t['breaker'] ?? '5/30/60')),
            $signer,
            $identityOf,
            $mount,
            (bool) ($config['options']['strip_prefix'] ?? false),
        );
    }
}
