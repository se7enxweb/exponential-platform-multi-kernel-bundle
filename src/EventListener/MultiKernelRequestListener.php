<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\EventListener;

use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Proxy\ErrorPageFactory;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Exponential\MultiKernel\Proxy\UpstreamException;
use Exponential\MultiKernel\Routing\RequestContext;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\Event\GetResponseForExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;

/**
 * Bundle routing (decision 56): routes of the table marked "bundle" are dispatched here.
 *
 * Order (decision 4): platform routes first (unless the only platform match is a catch-all such
 * as the legacy fallback), then the route table, then on a platform 404 the fallback chain, each
 * instance asked with matches(). A failing target is contained: the visitor gets the branded
 * error page with the correlation id.
 */
final class MultiKernelRequestListener implements EventSubscriberInterface
{
    /**
     * The timing of a dispatched request (MKB-R05), for the profiler panel.
     *
     * @var string
     */
    public const ATTR_TIMING = '_exp_mkb_timing';

    /**
     * @readonly
     */
    private RouteMatcher $matcher;
    /**
     * @readonly
     */
    private InstanceRegistry $registry;
    /**
     * @readonly
     */
    private ErrorPageFactory $errors;
    /**
     * @readonly
     */
    private ?RequestMatcherInterface $platformRouter = null;
    /**
     * @readonly
     */
    private bool $platformRoutesFirst = true;
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $catchAllRoutes = [];
    /**
     * @var list<string>
     *
     * @readonly
     */
    private array $fallback = [];

    /**
     * @param list<string> $catchAllRoutes
     * @param list<string> $fallback
     */
    public function __construct(RouteMatcher $matcher, InstanceRegistry $registry, ErrorPageFactory $errors, ?RequestMatcherInterface $platformRouter = null, bool $platformRoutesFirst = true, array $catchAllRoutes = [], array $fallback = [])
    {
        $this->matcher = $matcher;
        $this->registry = $registry;
        $this->errors = $errors;
        $this->platformRouter = $platformRouter;
        $this->platformRoutesFirst = $platformRoutesFirst;
        $this->catchAllRoutes = $catchAllRoutes;
        $this->fallback = $fallback;
    }

    /** @return array<string, array{string, int}|string|list<array{string, int}>> */
    public static function getSubscribedEvents(): array
    {
        return [
            // Before the RouterListener (32), so a table route answers without a platform route lookup
            // being turned into a 404 first; the platform router is consulted explicitly instead.
            KernelEvents::REQUEST => ['onKernelRequest', 40],
            KernelEvents::EXCEPTION => ['onKernelException', 8],
        ];
    }

    public function onKernelRequest(GetResponseEvent $event): void
    {
        if (!$event->isMasterRequest()) {
            return;
        }
        $request = $event->getRequest();
        $siteaccess = self::siteaccessName($request);
        $result = $this->matcher->match(RequestContext::fromRequest($request, $siteaccess));
        if (null === $result->winner || 'bundle' !== $result->winner->routing) {
            return;
        }
        if ($this->platformRoutesFirst && $this->platformMatches($request)) {
            return;
        }
        if (!$this->registry->has($result->winner->upstream)) {
            return;
        }

        $request->attributes->set(ProxyKernel::ATTR_SITEACCESS, $siteaccess);
        $request->attributes->set('_exp_mkb_route', $result->winner->name);
        $request->attributes->set(ProxyKernel::ATTR_REWRITE_BODY, $result->winner->rewriteBody);
        $event->setResponse($this->dispatch($request, $result->winner->upstream, $result->winner->name));
    }

    public function onKernelException(GetResponseForExceptionEvent $event): void
    {
        if (!$event->isMasterRequest() || [] === $this->fallback || !$event->getException() instanceof NotFoundHttpException) {
            return;
        }
        $request = $event->getRequest();
        foreach ($this->fallback as $name) {
            if (!$this->registry->has($name)) {
                continue;
            }
            $instance = $this->registry->get($name);
            if (!$instance->matches($request)) {
                continue;
            }
            $request->attributes->set(ProxyKernel::ATTR_SITEACCESS, self::siteaccessName($request));
            $event->setResponse($this->dispatch($request, $name, null));
            $event->allowCustomResponseCode();

            return;
        }
    }

    private function dispatch(Request $request, string $instanceName, ?string $route): Response
    {
        $correlationId = (string) ($request->attributes->get(ProxyKernel::ATTR_CORRELATION_ID) ?? ProxyKernel::newCorrelationId());
        $request->attributes->set(ProxyKernel::ATTR_CORRELATION_ID, $correlationId);

        $start = hrtime(true);
        try {
            // MKB-R05: the time to get the kernel (an in-process kernel boots here, once per
            // process) and to handle the request, for the profiler panel and the budget checks.
            $kernel = $this->registry->get($instanceName);
            $ready = hrtime(true);
            $response = $kernel->handle($request);
            $request->attributes->set(self::ATTR_TIMING, [
                'instance' => $instanceName,
                'route' => $route,
                'mode' => $kernel->getMode(),
                'kernel' => $kernel->getKernelType(),
                'boot_ms' => round(($ready - $start) / 1e6, 3),
                'handle_ms' => round((hrtime(true) - $ready) / 1e6, 3),
                'status' => $response->getStatusCode(),
                'correlation_id' => $correlationId,
            ]);

            return $response;
        } catch (UpstreamException $e) {
            return $this->errors->create($e->statusCode(), $correlationId, $instanceName, $route, $e->kind . ': ' . $e->getMessage());
        } catch (\Throwable $e) {
            return $this->errors->create(500, $correlationId, $instanceName, $route, get_class($e) . ': ' . $e->getMessage());
        }
    }

    private function platformMatches(Request $request): bool
    {
        if (null === $this->platformRouter) {
            return false;
        }
        try {
            $match = $this->platformRouter->matchRequest($request);
        } catch (RoutingException $exception) {
            return false;
        }

        return !\in_array($match['_route'] ?? '', $this->catchAllRoutes, true);
    }

    private static function siteaccessName(Request $request): ?string
    {
        $sa = $request->attributes->get('siteaccess');
        if (\is_object($sa) && property_exists($sa, 'name')) {
            return (string) $sa->name;
        }

        return \is_string($sa) ? $sa : null;
    }
}
