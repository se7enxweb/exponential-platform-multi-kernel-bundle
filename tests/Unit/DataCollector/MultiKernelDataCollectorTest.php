<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\DataCollector;

use Exponential\MultiKernel\DataCollector\MultiKernelDataCollector;
use Exponential\MultiKernel\EventListener\MultiKernelRequestListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** MKB-R05: the profiler panel shows the instance, the boot and handle times and the budget. */
final class MultiKernelDataCollectorTest extends TestCase
{
    public function testDispatchedRequestAgainstTheBudget(): void
    {
        $request = new Request();
        $request->attributes->set(MultiKernelRequestListener::ATTR_TIMING, ['instance' => 'blog', 'route' => 'blog', 'mode' => 'in-process', 'kernel' => 'wordpress', 'boot_ms' => 31.5, 'handle_ms' => 120.0, 'status' => 200, 'correlation_id' => 'abc']);
        $collector = new MultiKernelDataCollector();
        $collector->collect($request, new Response());
        self::assertTrue($collector->isDispatched());
        self::assertSame(50.0, $collector->getTiming()['budget_ms'], 'in-process: the boot counts');
        self::assertTrue($collector->getTiming()['within_budget']);

        $slow = new Request();
        $slow->attributes->set(MultiKernelRequestListener::ATTR_TIMING, ['instance' => 'shop', 'route' => null, 'mode' => 'proxy', 'kernel' => 'laravel', 'boot_ms' => 0.1, 'handle_ms' => 40.0, 'status' => 200, 'correlation_id' => 'def']);
        $collector->collect($slow, new Response());
        self::assertFalse($collector->getTiming()['within_budget'], 'proxied: the hop counts, 40 ms > 25 ms');
        self::assertSame('exp_mkb', $collector->getName());
    }

    public function testThePlatformsOwnRequest(): void
    {
        $collector = new MultiKernelDataCollector();
        $collector->collect(new Request(), new Response());
        self::assertFalse($collector->isDispatched());
        self::assertFileExists(__DIR__ . '/../../../src/Resources/views/Collector/multi_kernel.html.twig');
    }
}
