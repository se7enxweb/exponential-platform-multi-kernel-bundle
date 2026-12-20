<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Compatibility;

use Exponential\MultiKernel\Kernel\KernelMode;

/** The chosen mode and why (MKB-R01). The reason is recorded with the instance. */
final class ModeDecision
{
    public const string REASON_FITS = 'fits';
    public const string REASON_SYNERGY = 'synergy';
    public const string REASON_PHP = 'php';
    public const string REASON_DATABASE = 'db';
    public const string REASON_COLLISION = 'collision';
    public const string REASON_SECOND_INSTANCE = 'second-instance';
    public const string REASON_GATE = 'gate';
    public const string REASON_PROXY_ONLY = 'proxy-only';
    public const string REASON_FORCED = 'forced';
    public const string REASON_RESOLUTION = 'resolution';

    /**
     * @param bool|null $gateState true passed, false failed, null not proven yet
     */
    public function __construct(
        public readonly KernelMode $mode,
        public readonly string $reason,
        public readonly string $detail,
        public readonly ?string $gate = null,
        public readonly ?bool $gateState = null,
    ) {
    }

    /** The matrix notation: IP, PX or IP* (in-process once the gate passes; proxied until then). */
    public function cell(): string
    {
        if (self::REASON_GATE === $this->reason && null === $this->gateState) {
            return 'IP*';
        }

        return KernelMode::InProcess === $this->mode ? 'IP' : 'PX';
    }

    public function label(): string
    {
        return sprintf('%s (%s: %s)', $this->mode->value, $this->reason, $this->detail);
    }
}
