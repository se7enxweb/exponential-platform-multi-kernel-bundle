<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/**
 * Signing keys of one instance: the current key signs, the current and previous keys verify, so a
 * rotation never breaks requests in flight. In production the keys come from expSecrets.
 */
final class KeyRing
{
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    private array $keys;

    /** @param array<string, string> $keys key id => raw secret, current key first */
    public function __construct(array $keys)
    {
        $this->keys = $keys;
        if ([] === $keys) {
            throw new \InvalidArgumentException('A key ring needs at least one key.');
        }
        foreach ($keys as $id => $secret) {
            if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $id)) {
                throw new \InvalidArgumentException(sprintf('Invalid key id "%s".', $id));
            }
            if (\strlen($secret) < 32) {
                throw new \InvalidArgumentException(sprintf('Key "%s" is shorter than 32 bytes.', $id));
            }
        }
    }

    public function currentId(): string
    {
        return (string) array_key_first($this->keys);
    }

    public function current(): string
    {
        return $this->keys[$this->currentId()];
    }

    public function get(string $id): ?string
    {
        return $this->keys[$id] ?? null;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_map('strval', array_keys($this->keys));
    }

    public static function generateSecret(): string
    {
        return random_bytes(32);
    }

    /**
     * Keys from configuration: base64 secrets (a value that is not base64 is used as is).
     *
     * @param array<string, string> $keys
     */
    public static function fromBase64(array $keys): self
    {
        $out = [];
        foreach ($keys as $id => $secret) {
            $raw = base64_decode((string) $secret, true);
            $out[(string) $id] = false === $raw ? (string) $secret : $raw;
        }

        return new self($out);
    }
}
