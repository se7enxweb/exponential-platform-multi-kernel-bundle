<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Webhook;

final class WebhookRefusedException extends \RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(string $message, int $status)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
