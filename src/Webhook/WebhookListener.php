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

    /** @var \Exponential\MultiKernel\Hub\SummaryStore|null */
    private $summaries;

    /** @param array<string, string|null> $secrets instance name => webhook secret */
    public function __construct(CloudEventVerifier $verifier, PurgeDispatcher $purge, array $secrets, string $path = '/_exp_mkb/events', ?\Exponential\MultiKernel\Hub\SummaryStore $summaries = null)
    {
        $this->summaries = $summaries;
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
        // MKB-R13: the sender's id when it sent a sane one, so its logs and ours line up.
        $incoming = $request->headers->get('x-request-id');
        $incoming = \is_string($incoming) ? $incoming : '';
        $correlationId = 1 === preg_match('/^[A-Za-z0-9._-]{8,128}$/', $incoming) ? $incoming : ProxyKernel::newCorrelationId();
        if ('POST' !== $request->getMethod()) {
            $event->setResponse(self::tagged($correlationId, new JsonResponse(['error' => 'POST a signed CloudEvent.'], 405, ['allow' => 'POST'])));

            return;
        }
        $types = [CloudEventVerifier::TYPE];
        if (null !== $this->summaries) {
            $types[] = CloudEventVerifier::TYPE_SUMMARY_UPSERT;
            $types[] = CloudEventVerifier::TYPE_SUMMARY_DELETE;
        }
        try {
            $cloudEvent = $this->verifier->event($this->secrets[$instance] ?? '', (string) $request->getContent(), \is_string($sig = $request->headers->get('x-exp-mkb-signature')) ? $sig : null, $types);
        } catch (WebhookRefusedException $e) {
            $event->setResponse(self::tagged($correlationId, new JsonResponse(['error' => $e->getMessage(), 'correlation_id' => $correlationId], $e->status)));

            return;
        }
        if (CloudEventVerifier::TYPE !== $cloudEvent['type'] && null !== $this->summaries) {
            // MKB-R25: the summary hub, written to the read model of the instance the event is for.
            try {
                if (CloudEventVerifier::TYPE_SUMMARY_DELETE === $cloudEvent['type']) {
                    $removed = $this->summaries->delete($instance, (string) ($cloudEvent['data']['id'] ?? ''));
                    $event->setResponse(self::tagged($correlationId, new JsonResponse(['id' => $cloudEvent['id'], 'removed' => $removed, 'correlation_id' => $correlationId], 202)));
                } else {
                    $summary = \Exponential\MultiKernel\Hub\Summary::fromArray($instance, (array) $cloudEvent['data']);
                    $this->summaries->upsert($summary);
                    $event->setResponse(self::tagged($correlationId, new JsonResponse(['id' => $cloudEvent['id'], 'summary' => $summary->toArray(), 'correlation_id' => $correlationId], 202)));
                }
            } catch (\InvalidArgumentException $e) {
                $event->setResponse(self::tagged($correlationId, new JsonResponse(['error' => $e->getMessage(), 'correlation_id' => $correlationId], 400)));
            }

            return;
        }
        $verified = ['id' => (string) $cloudEvent['id'], 'tags' => array_values(array_map('strval', \array_slice((array) $cloudEvent['data']['tags'], 0, 500)))];
        $tags = array_map(static function (string $tag) use ($instance): string {
            return \Exponential\MultiKernel\Cache\TagNamespace::tag($instance, $tag);
        }, $verified['tags']);
        $results = $this->purge->purge($tags, $correlationId);
        $ok = [] === array_filter($results, static function (array $r): bool {
            return !$r['ok'];
        });
        $event->setResponse(self::tagged($correlationId, new JsonResponse(['id' => $verified['id'], 'tags' => $tags, 'layers' => $results, 'correlation_id' => $correlationId], $ok ? 202 : 502)));
    }

    private static function tagged(string $correlationId, JsonResponse $response): JsonResponse
    {
        $response->headers->set('x-request-id', $correlationId);

        return $response;
    }
}
