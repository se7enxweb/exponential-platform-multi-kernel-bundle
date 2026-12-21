<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * Unified search's platform half (MKB-R26): a full-text search in the platform's content
 * repository, run as the current reader, so the platform's own permissions decide what is found.
 * Duck-typed over the repository and router, so the bundle does not depend on them.
 * PHP 7.4 syntax: every branch.
 */
final class PlatformContentSearch implements PlatformSearchInterface
{
    private const QUERY = 'Ibexa\\Contracts\\Core\\Repository\\Values\\Content\\LocationQuery';
    private const FULL_TEXT = 'Ibexa\\Contracts\\Core\\Repository\\Values\\Content\\Query\\Criterion\\FullText';
    private const VISIBLE = 'Ibexa\\Contracts\\Core\\Repository\\Values\\Content\\Query\\Criterion\\Visibility';

    /** @var mixed Ibexa\Contracts\Core\Repository\Repository */
    private $repository;
    /** @var mixed Symfony\Component\Routing\Generator\UrlGeneratorInterface */
    private $router;

    /**
     * @param mixed $repository
     * @param mixed $router
     */
    public function __construct($repository = null, $router = null)
    {
        $this->repository = $repository;
        $this->router = $router;
    }

    public function search(string $text, array $roles, int $limit): array
    {
        /** @var mixed $repository */
        $repository = $this->repository;
        /** @var mixed $router */
        $router = $this->router;
        if (!\is_object($repository) || !method_exists($repository, 'getSearchService') || !class_exists(self::QUERY) || !class_exists(self::FULL_TEXT)) {
            return [];
        }
        $queryClass = self::QUERY;
        $fullText = self::FULL_TEXT;
        $visible = self::VISIBLE;
        $query = new $queryClass();
        $query->query = new $fullText($text);
        if (class_exists($visible)) {
            $query->filter = new $visible(\constant($visible . '::VISIBLE'));
        }
        $query->limit = $limit;
        $out = [];
        try {
            foreach ($repository->getSearchService()->findLocations($query)->searchHits as $hit) {
                $location = $hit->valueObject;
                $info = $location->getContentInfo();
                $url = \is_object($router) && method_exists($router, 'generate') ? (string) $router->generate('ibexa.url.alias', ['locationId' => $location->id], 0) : '';
                $out[] = [
                    'title' => (string) $info->name,
                    'url' => $url,
                    'summary' => '',
                    'updated' => $info->modificationDate instanceof \DateTimeInterface ? gmdate('Y-m-d\TH:i:s\Z', $info->modificationDate->getTimestamp()) : '',
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $out;
    }
}
