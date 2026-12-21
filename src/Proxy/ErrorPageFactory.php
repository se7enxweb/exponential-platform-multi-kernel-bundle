<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;

/**
 * The visitor-facing answer when a target fails (decision 55, MKB-R04/R33): the platform's branded
 * error page with the correlation id, and one log line with the same id, the target, the route and
 * the reason. The failure never leaks upstream details to the visitor.
 *
 * The page is a template file so a site can brand it; the default is plain HTML with no assets.
 */
final class ErrorPageFactory
{
    /**
     * @readonly
     */
    private ?string $templateFile = null;
    /**
     * @readonly
     */
    private LoggerInterface $logger;

    public function __construct(?string $templateFile = null, ?LoggerInterface $logger = null)
    {
        $logger ??= new NullLogger();
        $this->templateFile = $templateFile;
        $this->logger = $logger;
    }

    public function create(int $status, string $correlationId, string $target, ?string $route, string $reason): Response
    {
        $this->logger->error('Multi-kernel target failed', [
            'correlation_id' => $correlationId,
            'target' => $target,
            'route' => $route,
            'status' => $status,
            'reason' => $reason,
        ]);

        switch ($status) {
            case 503:
                $title = 'Service temporarily unavailable';
                break;
            case 504:
                $title = 'The page took too long to answer';
                break;
            default:
                $title = 'This page could not be loaded';
                break;
        }
        $template = null !== $this->templateFile && is_file($this->templateFile)
            ? (string) file_get_contents($this->templateFile)
            : self::DEFAULT_TEMPLATE;
        $html = strtr($template, [
            '{{ status }}' => (string) $status,
            '{{ title }}' => htmlspecialchars($title, ENT_QUOTES),
            '{{ correlation_id }}' => htmlspecialchars($correlationId, ENT_QUOTES),
        ]);

        $response = new Response($html, $status, ['content-type' => 'text/html; charset=UTF-8', 'x-request-id' => $correlationId]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        if (503 === $status) {
            $response->headers->set('retry-after', '60');
        }

        return $response;
    }

    /**
     * @var string
     */
    private const DEFAULT_TEMPLATE = <<<'HTML'
        <!DOCTYPE html>
        <html lang="en">
        <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ status }} {{ title }}</title></head>
        <body>
        <main>
        <h1>{{ title }}</h1>
        <p>Please try again in a moment.</p>
        <p><small>Reference: <code>{{ correlation_id }}</code></small></p>
        </main>
        </body>
        </html>
        HTML;
}
