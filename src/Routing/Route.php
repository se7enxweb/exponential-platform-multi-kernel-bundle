<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Routing;

/**
 * One entry of the declarative route table (MKB-R06).
 */
final class Route
{
    public const string ROUTING_BUNDLE = 'bundle';
    public const string ROUTING_EDGE = 'edge';

    /**
     * @param list<string> $methods    upper case; empty means every method
     * @param list<string> $siteaccess empty means every siteaccess
     */
    public function __construct(
        public readonly string $name,
        public readonly string $upstream,
        public readonly ?string $path = null,
        public readonly ?string $pathPattern = null,
        public readonly ?string $host = null,
        public readonly array $methods = [],
        public readonly array $siteaccess = [],
        public readonly int $priority = 0,
        public readonly string $routing = self::ROUTING_BUNDLE,
        public readonly bool $stripPrefix = false,
        public readonly bool $rewriteBody = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data a normalized entry from the configuration tree
     */
    public static function fromArray(string $name, array $data): self
    {
        return new self(
            $name,
            (string) $data['upstream'],
            isset($data['path']) ? (string) $data['path'] : null,
            isset($data['path_pattern']) ? (string) $data['path_pattern'] : null,
            isset($data['host']) ? strtolower((string) $data['host']) : null,
            array_values(array_map('strtoupper', $data['methods'] ?? [])),
            array_values($data['siteaccess'] ?? []),
            (int) ($data['priority'] ?? 0),
            (string) ($data['routing'] ?? self::ROUTING_BUNDLE),
            (bool) ($data['strip_prefix'] ?? false),
            (bool) ($data['rewrite_body'] ?? false),
        );
    }

    /** @return array<string, mixed> the entry as written to the YAML route table (defaults left out) */
    public function toArray(): array
    {
        $out = ['upstream' => $this->upstream];
        if (null !== $this->path) {
            $out['path'] = $this->path;
        }
        if (null !== $this->pathPattern) {
            $out['path_pattern'] = $this->pathPattern;
        }
        if (null !== $this->host) {
            $out['host'] = $this->host;
        }
        if ([] !== $this->methods) {
            $out['methods'] = $this->methods;
        }
        if ([] !== $this->siteaccess) {
            $out['siteaccess'] = $this->siteaccess;
        }
        if (0 !== $this->priority) {
            $out['priority'] = $this->priority;
        }
        if (self::ROUTING_BUNDLE !== $this->routing) {
            $out['routing'] = $this->routing;
        }
        if ($this->rewriteBody) {
            $out['rewrite_body'] = true;
        }
        if ($this->stripPrefix) {
            $out['strip_prefix'] = true;
        }

        return $out;
    }

    /**
     * How specific the route is; used to order routes of equal priority. Host beats no host, a
     * longer literal path beats a shorter one, a method or siteaccess restriction adds a little.
     */
    public function specificity(): int
    {
        $score = 0;
        if (null !== $this->host) {
            $score += str_starts_with($this->host, '*.') ? 5000 : 10000;
        }
        if (null !== $this->path) {
            $score += 10 * \strlen(rtrim($this->path, '/'));
        }
        if (null !== $this->pathPattern) {
            $score += 10 * \strlen(self::literalPrefix($this->pathPattern));
        }
        if ([] !== $this->methods) {
            ++$score;
        }
        if ([] !== $this->siteaccess) {
            ++$score;
        }

        return $score;
    }

    /** The literal start of a path pattern ("#^/shop/(\d+)#" gives "/shop/"). */
    public static function literalPrefix(string $pattern): string
    {
        $delimiter = $pattern[0] ?? '#';
        $body = substr($pattern, 1, (int) strrpos($pattern, $delimiter) - 1);
        $body = ltrim($body, '^');
        if (preg_match('~^(?:[^\\\\.\[\](){}*+?|^$]|\\\\/)*~', $body, $m)) {
            return str_replace('\\/', '/', $m[0]);
        }

        return '';
    }
}
