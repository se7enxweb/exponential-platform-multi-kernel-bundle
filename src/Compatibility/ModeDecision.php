<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Compatibility;

use Exponential\MultiKernel\Kernel\KernelMode;

/** The chosen mode and why (MKB-R01). The reason is recorded with the instance. */
final class ModeDecision
{
    /**
     * @readonly
     */
    public KernelMode $mode;
    /**
     * @readonly
     */
    public string $reason;
    /**
     * @readonly
     */
    public string $detail;
    /**
     * @readonly
     */
    public ?string $gate = null;
    /**
     * @var bool|null
     * @readonly
     */
    public ?bool $gateState = null;
    /**
     * @var string
     */
    public const REASON_FITS = 'fits';
    /**
     * @var string
     */
    public const REASON_SYNERGY = 'synergy';
    /**
     * @var string
     */
    public const REASON_PHP = 'php';
    /**
     * @var string
     */
    public const REASON_DATABASE = 'db';
    /**
     * @var string
     */
    public const REASON_COLLISION = 'collision';
    /**
     * @var string
     */
    public const REASON_SECOND_INSTANCE = 'second-instance';
    /**
     * @var string
     */
    public const REASON_GATE = 'gate';
    /**
     * @var string
     */
    public const REASON_PROXY_ONLY = 'proxy-only';
    /**
     * @var string
     */
    public const REASON_FORCED = 'forced';
    /**
     * @var string
     */
    public const REASON_RESOLUTION = 'resolution';

    /**
     * @param bool|null $gateState true passed, false failed, null not proven yet
     * @param mixed $mode
     */
    public function __construct($mode, string $reason, string $detail, ?string $gate = null, ?bool $gateState = null)
    {
        $this->mode = $mode;
        $this->reason = $reason;
        $this->detail = $detail;
        $this->gate = $gate;
        $this->gateState = $gateState;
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
