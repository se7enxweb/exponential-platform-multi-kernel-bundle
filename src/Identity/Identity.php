<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/** Who the platform says the visitor is, as handed to an upstream. Anonymous has a null user id. */
final class Identity
{
    /** @param list<string> $roles foreign roles, already mapped by the role map */
    public function __construct(
        public readonly ?string $userId,
        public readonly ?string $login,
        public readonly array $roles = [],
        public readonly ?string $siteaccess = null,
        public readonly ?string $language = null,
    ) {
    }

    public static function anonymous(?string $siteaccess = null, ?string $language = null): self
    {
        return new self(null, null, [], $siteaccess, $language);
    }

    public function isAnonymous(): bool
    {
        return null === $this->userId;
    }
}
