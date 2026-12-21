<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Webhook;

/**
 * MKB-R24: an upstream asks for an invalidation with a CloudEvent (structured JSON, spec 1.0) that
 * it signs with its webhook secret:
 *
 *   X-Exp-Mkb-Signature: t=<unix time>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>
 *
 * Refused: no or a wrong signature, a time more than max age from now, an event id (with its
 * source) seen before, a malformed event. PHP 7.4 syntax: every branch.
 */
final class CloudEventVerifier
{
    public const TYPE = 'com.exponential.mkb.cache.invalidate';

    /** @var FileEventStore */
    private $seen;

    /** @var int */
    private $maxAge;

    public function __construct(FileEventStore $seen, int $maxAge = 300)
    {
        $this->seen = $seen;
        $this->maxAge = max(1, $maxAge);
    }

    public static function sign(string $secret, string $body, int $time): string
    {
        return sprintf('t=%d,v1=%s', $time, hash_hmac('sha256', $time . '.' . $body, $secret));
    }

    /** MKB-R25: a summary to publish or replace (data: the summary's fields). */
    public const TYPE_SUMMARY_UPSERT = 'com.exponential.mkb.summary.upsert';

    /** MKB-R25: a summary to remove (data.id). */
    public const TYPE_SUMMARY_DELETE = 'com.exponential.mkb.summary.delete';

    /**
     * An invalidation event (MKB-R24).
     *
     * @return array{tags: list<string>, id: string}
     *
     * @throws WebhookRefusedException
     */
    public function verify(string $secret, string $body, ?string $signature, ?int $now = null): array
    {
        $event = $this->event($secret, $body, $signature, [self::TYPE], $now);
        $tags = $event['data']['tags'];

        return ['tags' => array_values(array_map('strval', \array_slice((array) $tags, 0, 500))), 'id' => (string) $event['id']];
    }

    /**
     * Any accepted event, checked: signature, age, CloudEvents 1.0 shape, type, replay.
     *
     * @param list<string> $types
     *
     * @return array<string, mixed> the event
     *
     * @throws WebhookRefusedException
     */
    public function event(string $secret, string $body, ?string $signature, array $types, ?int $now = null): array
    {
        $now = $now ?? time();
        if ('' === $secret) {
            throw new WebhookRefusedException('This instance has no webhook secret.', 404);
        }
        if (null === $signature || !preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', trim($signature), $m)) {
            throw new WebhookRefusedException('Unsigned event.', 401);
        }
        if (!hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2])) {
            throw new WebhookRefusedException('Wrong signature.', 401);
        }
        if (abs($now - (int) $m[1]) > $this->maxAge) {
            throw new WebhookRefusedException('The event is too old (or from the future).', 401);
        }
        $event = json_decode($body, true);
        if (!\is_array($event) || '1.0' !== ($event['specversion'] ?? null) || !\in_array($event['type'] ?? null, $types, true)
            || !\is_string($event['id'] ?? null) || '' === $event['id'] || !\is_string($event['source'] ?? null)) {
            throw new WebhookRefusedException(sprintf('Not a CloudEvent 1.0 of type %s with id and source.', implode(' or ', $types)), 400);
        }
        if (self::TYPE === $event['type'] && (!\is_array($event['data']['tags'] ?? null) || [] === $event['data']['tags'])) {
            throw new WebhookRefusedException('data.tags must list at least one tag.', 400);
        }
        if (self::TYPE !== $event['type'] && !\is_array($event['data'] ?? null)) {
            throw new WebhookRefusedException('data must be an object.', 400);
        }
        if (!$this->seen->claim($event['source'] . ' ' . $event['id'], (int) $m[1] + $this->maxAge, $now)) {
            throw new WebhookRefusedException('This event was delivered before (replay).', 409);
        }

        return $event;
    }
}
