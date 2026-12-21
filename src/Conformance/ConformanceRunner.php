<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Conformance;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Profile\Profile;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\UpstreamException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a profile's conformance probes against a proxied instance, through the same ProxyKernel the
 * platform uses for visitors (MKB-R32). Every response is also checked against the bridge's own
 * rules: a correlation id, no hop-by-hop headers, cookies scoped to the public path, no redirect to
 * the upstream's internal address. A missing page must stay the upstream's 404, never a 5xx.
 * PHP 7.4 syntax: every branch.
 */
final class ConformanceRunner
{
    public const MISSING_PATH = '/__mkb_conformance_missing__';

    /** @return array{result: string, profile: string, instance: string, checks: list<array{check: string, ok: bool, detail: string}>, p95_ms: float|null} */
    public function run(ForeignKernelInterface $kernel, Profile $profile, string $publicBase, int $samples = 20): array
    {
        $publicBase = rtrim($publicBase, '/');
        $basePath = rtrim((string) parse_url($publicBase, PHP_URL_PATH), '/');
        $checks = [];
        $add = static function (string $check, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
        };

        $probes = $profile->probes();
        $probes[] = ['name' => 'missing page stays a 404', 'method' => 'GET', 'path' => $profile->missingPath(), 'expect' => ['status' => [404, 410]]];
        foreach ($probes as $probe) {
            $response = $this->send($kernel, $probe['method'], $publicBase . $probe['path'], $error);
            if (null === $response) {
                $add($probe['name'], false, 'upstream failed: ' . $error);
                continue;
            }
            $detail = '';
            $ok = self::expected($response, $probe['expect'], $detail);
            $add($probe['name'], $ok, (string) $detail);
            foreach (self::bridgeRules($response, $basePath) as [$rule, $ok, $why]) {
                $add($probe['name'] . ': ' . $rule, $ok, $why);
            }
        }

        $p95 = null;
        if (null !== $profile->p95() && [] !== $profile->probes()) {
            $first = $profile->probes()[0];
            $times = [];
            $failures = 0;
            for ($i = 0; $i < $samples; ++$i) {
                $t = microtime(true);
                if (null === $this->send($kernel, $first['method'], $publicBase . $first['path'], $error)) {
                    ++$failures;
                }
                $times[] = (microtime(true) - $t) * 1000;
            }
            sort($times);
            $p95 = round($times[(int) min(\count($times) - 1, floor(0.95 * \count($times)))], 1);
            $add(sprintf('p95 of %d requests at most %d ms', $samples, $profile->p95()), 0 === $failures && $p95 <= $profile->p95(), 0 === $failures ? sprintf('%.1f ms', $p95) : sprintf('%d of %d requests failed', $failures, $samples));
        }

        $failed = array_filter($checks, static function (array $c): bool {
            return !$c['ok'];
        });

        return ['result' => [] === $failed ? 'pass' : 'fail', 'profile' => $profile->name(), 'instance' => $kernel->getName(), 'checks' => $checks, 'p95_ms' => $p95];
    }

    private function send(ForeignKernelInterface $kernel, string $method, string $url, ?string &$error): ?Response
    {
        $error = null;
        try {
            return $kernel->handle(Request::create($url, $method, [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
        } catch (UpstreamException $e) {
            $error = $e->kind . ': ' . $e->getMessage();
        } catch (\Throwable $e) {
            $error = \get_class($e) . ': ' . $e->getMessage();
        }

        return null;
    }

    /** Symfony 3.4's HeaderBag::get() may return an array; the first value as a string. */
    private static function header(Response $response, string $name, string $default): string
    {
        $value = $response->headers->get($name, $default);

        return \is_array($value) ? (string) ($value[0] ?? $default) : (string) $value;
    }

    /** @param array<string, mixed> $expect */
    public static function expected(Response $response, array $expect, string &$detail = ''): bool
    {
        $status = $response->getStatusCode();
        $detail = 'status ' . $status;
        if (isset($expect['status']) && !\in_array($status, array_map('intval', (array) $expect['status']), true)) {
            $detail .= ', expected ' . implode('/', (array) $expect['status']);

            return false;
        }
        if (isset($expect['body_contains']) && false === strpos((string) $response->getContent(), (string) $expect['body_contains'])) {
            $detail .= ', body lacks "' . $expect['body_contains'] . '"';

            return false;
        }
        if (isset($expect['header']) && !$response->headers->has((string) $expect['header'])) {
            $detail .= ', no ' . $expect['header'] . ' header';

            return false;
        }

        return true;
    }

    /** @return list<array{0: string, 1: bool, 2: string}> */
    public static function bridgeRules(Response $response, string $basePath): array
    {
        $out = [];
        $out[] = ['correlation id', $response->headers->has('x-request-id'), self::header($response, 'x-request-id', 'missing')];
        $hop = array_values(array_intersect(array_keys($response->headers->all()), array_diff(ForwardedHeaders::HOP_BY_HOP, ['transfer-encoding'])));
        $out[] = ['no hop-by-hop headers', [] === $hop, [] === $hop ? 'none' : implode(', ', $hop)];
        foreach ($response->headers->getCookies() as $cookie) {
            $path = $cookie->getPath();
            $ok = '' === $basePath || $path === $basePath || 0 === strpos($path, $basePath . '/');
            $out[] = ['cookie ' . $cookie->getName() . ' scoped to ' . ('' === $basePath ? '/' : $basePath), $ok, 'path ' . $path];
        }
        $location = $response->headers->has('location') ? self::header($response, 'location', '') : null;
        if (null !== $location) {
            $internal = (bool) preg_match('#^https?://(127\.|10\.|192\.168\.|localhost|[^/]*\.internal)#', $location);
            $out[] = ['redirect points to the public site', !$internal, $location];
        }

        return $out;
    }
}
