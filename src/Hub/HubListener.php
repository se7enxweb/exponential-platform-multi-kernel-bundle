<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shared layer's HTTP side (MKB-R25 to R28), under `/_exp_mkb/`:
 *
 *   GET  summaries[?q=&type=&language=&instance=&limit=&offset=]   REST list
 *   GET  summaries/<instance>/<id>                                    REST item
 *   POST graphql {query, variables}                                   GraphQL (webonyx/graphql-php)
 *   GET  openapi.json, schema.graphql                                 the published schemas
 *   GET  search?q=                                                    platform and foreign results
 *   GET  menu.json, menu.html                                         the menu contract, tagged exp-mkb.menu
 *
 * Every answer is filtered by the reader's visibilities (R28); answers that depend on more than
 * `public` are private to the reader. It is the controller of the route `exponential_multi_kernel_hub`
 * (Resources/config/routing/hub.yaml), so the platform's firewall has run before it.
 * PHP 7.4 syntax: every branch.
 */
final class HubListener
{
    /** @var SummaryStore */
    private $store;
    /** @var Visibility */
    private $visibility;
    /** @var MenuProvider */
    private $menu;
    /** @var PlatformSearchInterface|null */
    private $platformSearch;
    /** @var object|null Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface */
    private $tokens;
    /** @var PlatformRoles|null */
    private $platformRoles;

    /**
     * @param object|null $tokens the platform's security token storage
     */
    public function __construct(SummaryStore $store, Visibility $visibility, MenuProvider $menu, ?PlatformSearchInterface $platformSearch = null, $tokens = null, ?PlatformRoles $platformRoles = null)
    {
        $this->platformRoles = $platformRoles;
        $this->store = $store;
        $this->visibility = $visibility;
        $this->menu = $menu;
        $this->platformSearch = $platformSearch;
        $this->tokens = $tokens;
    }

    /** The route's controller. */
    public function __invoke(Request $request, string $route): Response
    {
        return $this->answer($request, $route, $this->roles()) ?? new JsonResponse(['error' => 'Not found.'], 404);
    }

    /** @param list<string> $roles */
    public function answer(Request $request, string $route, array $roles): ?Response
    {
        $visibilities = $this->visibility->allowed($roles);
        $q = $request->query;
        switch (true) {
            case 'summaries' === $route:
                $items = $this->store->search($visibilities, self::s($q->get('q')), self::s($q->get('type')), self::s($q->get('language')), self::s($q->get('instance')), (int) $q->get('limit', 50), (int) $q->get('offset', 0));

                return $this->json(['items' => array_map(static fn (Summary $s): array => $s->toArray(), $items)], $visibilities);
            case 1 === preg_match('#^summaries/([^/]+)/(.+)$#', $route, $m):
                $s = $this->store->get(rawurldecode($m[1]), rawurldecode($m[2]));
                if (null === $s || !\in_array($s->visibility, $visibilities, true)) {
                    return new JsonResponse(['error' => 'Not found.'], 404);
                }

                return $this->json($s->toArray(), $visibilities);
            case 'search' === $route:
                $text = (string) self::s($q->get('q'));
                $limit = max(1, min(100, (int) $q->get('limit', 20)));
                $items = [];
                if (null !== $this->platformSearch && '' !== $text) {
                    foreach ($this->platformSearch->search($text, $roles, $limit) as $hit) {
                        $items[] = $hit + ['source' => 'platform'];
                    }
                }
                foreach ($this->store->search($visibilities, $text, null, null, null, $limit) as $s) {
                    $items[] = ['title' => $s->title, 'url' => $s->url, 'summary' => $s->summary, 'updated' => $s->updated, 'source' => $s->instance];
                }
                usort($items, static fn (array $a, array $b): int => strcmp((string) $b['updated'], (string) $a['updated']));

                return $this->json(['items' => \array_slice($items, 0, $limit)], $visibilities);
            case 'menu.json' === $route:
                return $this->tagged($this->json(['items' => $this->menu->tree($visibilities)], $visibilities));
            case 'menu.html' === $route:
                $response = new Response(MenuProvider::html($this->menu->tree($visibilities)), 200, ['content-type' => 'text/html; charset=UTF-8']);

                return $this->tagged($this->cacheable($response, $visibilities));
            case 'openapi.json' === $route:
                return new Response((string) file_get_contents(__DIR__ . '/../Resources/hub/openapi.json'), 200, ['content-type' => 'application/json']);
            case 'schema.graphql' === $route:
                return new Response((string) file_get_contents(__DIR__ . '/../Resources/hub/schema.graphql'), 200, ['content-type' => 'text/plain; charset=UTF-8']);
            case 'graphql' === $route:
                return $this->graphql($request, $visibilities, $roles);
        }

        return null;
    }

    /**
     * @param list<string> $visibilities
     * @param list<string> $roles
     */
    private function graphql(Request $request, array $visibilities, array $roles): Response
    {
        if (!class_exists(\GraphQL\GraphQL::class)) {
            return new JsonResponse(['errors' => [['message' => 'GraphQL needs webonyx/graphql-php.']]], 501);
        }
        $body = json_decode((string) $request->getContent(), true);
        $query = \is_array($body) ? (string) ($body['query'] ?? '') : (string) $request->query->get('query', '');
        $variables = \is_array($body) && \is_array($body['variables'] ?? null) ? $body['variables'] : null;
        $schema = \GraphQL\Utils\BuildSchema::build((string) file_get_contents(__DIR__ . '/../Resources/hub/schema.graphql'));
        $store = $this->store;
        $menu = $this->menu;
        $root = [
            'summaries' => static fn ($root, array $a): array => array_map(static fn (Summary $s): array => $s->toArray(), $store->search($visibilities, $a['q'] ?? null, $a['type'] ?? null, $a['language'] ?? null, $a['instance'] ?? null, (int) ($a['limit'] ?? 50), (int) ($a['offset'] ?? 0))),
            'summary' => static function ($root, array $a) use ($store, $visibilities): ?array {
                $s = $store->get((string) $a['instance'], (string) $a['id']);

                return null !== $s && \in_array($s->visibility, $visibilities, true) ? $s->toArray() : null;
            },
            'menu' => static fn (): array => $menu->tree($visibilities),
        ];
        $result = \GraphQL\GraphQL::executeQuery($schema, $query, $root, null, $variables)->toArray();

        return $this->json($result, $visibilities);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $visibilities
     */
    private function json(array $data, array $visibilities): Response
    {
        return $this->cacheable(new JsonResponse($data), $visibilities);
    }

    /** @param list<string> $visibilities */
    private function cacheable(Response $response, array $visibilities): Response
    {
        if (['public'] === $visibilities) {
            $response->setPublic();
            $response->setMaxAge(60);
        } else {
            $response->setPrivate();
        }

        return $response;
    }

    private function tagged(Response $response): Response
    {
        $existing = $response->headers->get('xkey');
        $response->headers->set('xkey', trim((\is_string($existing) ? $existing : '') . ' ' . MenuProvider::TAG));

        return $response;
    }

    /** @return list<string> */
    private function roles(): array
    {
        $token = null !== $this->tokens && method_exists($this->tokens, 'getToken') ? $this->tokens->getToken() : null;
        $names = [];
        if (\is_object($token) && method_exists($token, 'getRoleNames')) {
            $names = array_map('strval', $token->getRoleNames());
        } elseif (\is_object($token) && method_exists($token, 'getRoles')) {
            // Symfony 3.4 (platform 2.5): Role objects.
            foreach ($token->getRoles() as $role) {
                $names[] = \is_object($role) && method_exists($role, 'getRole') ? (string) $role->getRole() : (string) $role;
            }
        }
        if (null !== $this->platformRoles) {
            $names = array_merge($names, $this->platformRoles->names());
        }

        return array_values(array_unique($names));
    }

    /** @param mixed $value */
    private static function s($value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
