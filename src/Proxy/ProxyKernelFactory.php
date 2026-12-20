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

/** Builds the proxy instance of any kernel type from its configuration. */
final class ProxyKernelFactory implements KernelFactoryInterface
{
    /** @param (\Closure(\Symfony\Component\HttpFoundation\Request): \Exponential\MultiKernel\Identity\Identity)|null $identity */
    public function __construct(
        private readonly ForwardedHeaders $forwarded,
        private readonly ?\Closure $identity = null,
    ) {
    }

    public function supports(string $kernelType, KernelMode $mode, array $config): bool
    {
        return KernelMode::Proxy === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $t = $config['transport'] ?? [];
        if (($t['type'] ?? 'fastcgi') !== 'fastcgi') {
            throw new \LogicException(sprintf('Instance "%s": only the FastCGI transport is available in this version.', $name));
        }
        if (empty($t['address']) || empty($t['script_filename'])) {
            throw new \LogicException(sprintf('Instance "%s": transport.address and transport.script_filename are required for FastCGI.', $name));
        }
        $transport = new FastCgiTransport(
            new Client((string) $t['address'], (int) ($t['connect_timeout_ms'] ?? 1000), (int) ($t['read_timeout_ms'] ?? 15000)),
            (string) $t['script_filename'],
            (string) ($config['root'] ?? \dirname((string) $t['script_filename'])),
            (string) ($t['script_name'] ?? '/index.php'),
        );

        $publicBase = (string) ($config['public_base_url'] ?? '');
        $mapper = new ResponseMapper($name, $publicBase, $config['upstream_base_urls'] ?? [], (bool) ($config['prefix_cookies'] ?? false));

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

        return new ProxyKernel(
            $name,
            (string) $config['kernel'],
            $transport,
            $this->forwarded,
            $mapper,
            CircuitBreaker::fromSpec((string) ($t['breaker'] ?? '5/30/60')),
            $signer,
            $this->identity,
            $mount,
            (bool) ($config['options']['strip_prefix'] ?? false),
        );
    }
}
