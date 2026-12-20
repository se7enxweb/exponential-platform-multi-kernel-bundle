<?php

namespace MkbGateApp;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** A separate Symfony 8 application, its own kernel, routes and container, for the WP0 gate. */
final class GateKernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    protected function configureContainer(ContainerConfigurator $c): void
    {
        $c->extension('framework', [
            'secret' => 'gate-app-secret',
            'test' => false,
            'http_method_override' => false,
            'session' => ['handler_id' => null, 'storage_factory_id' => 'session.storage.factory.mock_file', 'name' => 'GATEAPPSESSID'],
            'router' => ['utf8' => true],
        ]);
        $c->services()->set('gate.counter', \ArrayObject::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('hello', '/sf/hello')->controller([self::class, 'hello']);
    }

    public function hello(Request $request): JsonResponse
    {
        $counter = $this->getContainer()->get('gate.counter');
        $counter['n'] = ($counter['n'] ?? 0) + 1;

        return new JsonResponse([
            'app' => 'symfony-8', // the gate app; on 5.x it runs on Synergy 7.4
            'symfony' => self::VERSION,
            'container' => $this->getContainer()::class,
            'count' => $counter['n'],
        ]);
    }
}
