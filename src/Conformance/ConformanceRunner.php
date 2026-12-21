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

        $csrf = $profile->csrf();
        if (null !== $csrf) {
            foreach ($this->csrf($kernel, $publicBase, $csrf) as [$check, $ok, $why]) {
                $add($check, $ok, $why);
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

    /**
     * MKB-R21: the form is fetched, then posted with its token and without it; the proxy must pass
     * both through unchanged, so the upstream accepts the first and refuses the second.
     *
     * @param array<string, mixed> $csrf
     *
     * @return list<array{string, bool, string}>
     */
    private function csrf(ForeignKernelInterface $kernel, string $publicBase, array $csrf): array
    {
        $out = [];
        foreach (['with_token', 'without_token'] as $variant) {
            $jar = [];
            $form = $this->send($kernel, 'GET', $publicBase . $csrf['form'], $error, $jar);
            if (null === $form) {
                $out[] = ['csrf form', false, 'upstream failed: ' . $error];

                return $out;
            }
            if (!preg_match('#' . str_replace('#', '\\#', (string) $csrf['token']) . '#', (string) $form->getContent(), $m)) {
                $out[] = ['csrf form', false, 'no token found in ' . $csrf['form']];

                return $out;
            }
            $fields = array_map('strval', (array) ($csrf['fields'] ?? []));
            if ('with_token' === $variant) {
                $fields[$m[1]] = $m[2] ?? '1';
            }
            $response = $this->send($kernel, 'POST', $publicBase . $csrf['action'], $error, $jar, $fields);
            if (null !== $response && !empty($csrf['follow']) && $response->isRedirection() && $response->headers->has('location')) {
                $location = (string) $response->headers->get('location');
                $url = 0 === strncmp($location, 'http', strlen('http')) ? $location : rtrim((string) preg_replace('#^(https?://[^/]+).*$#', '$1', $publicBase), '/') . '/' . ltrim($location, '/');
                $response = $this->send($kernel, 'GET', $url, $error, $jar);
            }
            $name = 'with_token' === $variant ? 'csrf: form posted with its token is accepted' : 'csrf: form posted without its token is refused';
            if (null === $response) {
                $out[] = [$name, false, 'upstream failed: ' . $error];
                continue;
            }
            $expect = (array) $csrf[$variant];
            $detail = '';
            $ok = self::expected($response, $expect, $detail);
            if ($ok && isset($expect['body_lacks']) && false !== strpos((string) $response->getContent(), (string) $expect['body_lacks'])) {
                $ok = false;
                $detail .= ', body has "' . $expect['body_lacks'] . '"';
            }
            $out[] = [$name, $ok, $detail];
        }

        return $out;
    }

    /**
     * @param array<string, string> $jar    cookies the upstream set so far, sent back and updated
     * @param array<string, string> $fields form fields for a POST
     */
    private function send(ForeignKernelInterface $kernel, string $method, string $url, ?string &$error, array &$jar = [], array $fields = []): ?Response
    {
        $error = null;
        try {
            $server = ['REMOTE_ADDR' => '127.0.0.1'];
            $content = null;
            if ([] !== $fields) {
                // A real form post: the body travels upstream, not only the parsed parameters.
                $content = http_build_query($fields);
                $server['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
            }
            $request = Request::create($url, $method, $fields, $jar, [], $server, $content);
            if ([] !== $jar) {
                $request->headers->set('cookie', implode('; ', array_map(static fn (string $k, string $v): string => $k . '=' . rawurlencode($v), array_keys($jar), $jar)));
            }
            $response = $kernel->handle($request);
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->isCleared()) {
                    unset($jar[$cookie->getName()]);
                } else {
                    $jar[$cookie->getName()] = (string) $cookie->getValue();
                }
            }

            return $response;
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
