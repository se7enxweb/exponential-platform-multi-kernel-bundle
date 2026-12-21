<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\DataCollector;

use Exponential\MultiKernel\EventListener\MultiKernelRequestListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;

/**
 * The Symfony profiler panel of the Multi-Kernel Bridge (MKB-R05): which instance served the
 * request, in which mode, how long getting the kernel took (an in-process kernel boots then, once
 * per process) and how long it handled the request, against the latency budget.
 */
final class MultiKernelDataCollector extends DataCollector
{
    /**
     * p95 budgets in ms (MKB-R05): the in-process boot, a same-host FastCGI or HTTP hop.
     *
     * @var mixed[]
     */
    public const BUDGET_MS = ['in-process boot' => 50.0, 'proxy hop' => 25.0];

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $timing = $request->attributes->get(MultiKernelRequestListener::ATTR_TIMING);
        $this->data = \is_array($timing) ? $timing : [];
        if ([] !== $this->data) {
            $budget = 'in-process' === $this->data['mode'] ? self::BUDGET_MS['in-process boot'] : self::BUDGET_MS['proxy hop'];
            $measured = 'in-process' === $this->data['mode'] ? (float) $this->data['boot_ms'] : (float) $this->data['handle_ms'];
            $this->data['budget_ms'] = $budget;
            $this->data['within_budget'] = $measured <= $budget;
        }
    }

    public function getName(): string
    {
        return 'exp_mkb';
    }

    public function reset(): void
    {
        $this->data = [];
    }

    /** @return array<string, mixed> */
    public function getTiming(): array
    {
        return \is_array($this->data) ? $this->data : [];
    }

    public function isDispatched(): bool
    {
        return [] !== $this->getTiming();
    }
}
