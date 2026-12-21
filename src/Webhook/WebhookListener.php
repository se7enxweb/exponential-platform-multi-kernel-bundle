<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Webhook;

use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Proxy\ProxyKernel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `POST <path>/<instance>` (default `/_exp_mkb/events/<instance>`): a signed CloudEvent from an
 * upstream invalidates its tags on every cache layer at once (MKB-R24). The tags are namespaced to
 * the instance the event is for, so an upstream can only purge its own pages. Answers 202 with the
 * layers' results, or 400, 401, 404 or 409. PHP 7.4 syntax: every branch.
 */
final class WebhookListener implements EventSubscriberInterface
{
    /** @var CloudEventVerifier */
    private $verifier;

    /** @var PurgeDispatcher */
    private $purge;

    /** @var array<string, string> */
    private $secrets;

    /** @var string */
    private $path;

    /** @param array<string, string|null> $secrets instance name => webhook secret */
    public function __construct(CloudEventVerifier $verifier, PurgeDispatcher $purge, array $secrets, string $path = '/_exp_mkb/events')
    {
        $this->verifier = $verifier;
        $this->purge = $purge;
        $this->secrets = array_map('strval', array_filter($secrets, static function ($s): bool {
            return null !== $s && '' !== $s;
        }));
        $this->path = rtrim($path, '/');
    }

    /** @return array<string, array{string, int}> */
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 300]];
    }

    /** @param \Symfony\Component\HttpKernel\Event\GetResponseEvent $event */
    public function onKernelRequest($event): void
    {
        $request = $event->getRequest();
        $prefix = $this->path . '/';
        $pathInfo = $request->getPathInfo();
        if (0 !== strpos($pathInfo, $prefix)) {
            return;
        }
        $instance = (string) substr($pathInfo, \strlen($prefix));
        if ('POST' !== $request->getMethod()) {
            $event->setResponse(new JsonResponse(['error' => 'POST a signed CloudEvent.'], 405, ['allow' => 'POST']));

            return;
        }
        $correlationId = ProxyKernel::newCorrelationId();
        try {
            $verified = $this->verifier->verify($this->secrets[$instance] ?? '', (string) $request->getContent(), \is_string($sig = $request->headers->get('x-exp-mkb-signature')) ? $sig : null);
        } catch (WebhookRefusedException $e) {
            $event->setResponse(new JsonResponse(['error' => $e->getMessage(), 'correlation_id' => $correlationId], $e->status));

            return;
        }
        $tags = array_map(static function (string $tag) use ($instance): string {
            return $instance . ':' . $tag;
        }, $verified['tags']);
        $results = $this->purge->purge($tags, $correlationId);
        $ok = [] === array_filter($results, static function (array $r): bool {
            return !$r['ok'];
        });
        $event->setResponse(new JsonResponse(['id' => $verified['id'], 'tags' => $tags, 'layers' => $results, 'correlation_id' => $correlationId], $ok ? 202 : 502));
    }
}
