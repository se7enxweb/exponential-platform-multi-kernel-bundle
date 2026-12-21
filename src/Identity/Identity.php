<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/** Who the platform says the visitor is, as handed to an upstream. Anonymous has a null user id. */
final class Identity
{
    /**
     * @readonly
     */
    public ?string $userId;
    /**
     * @readonly
     */
    public ?string $login;
    /**
     * @var list<string>
     *
     * @readonly
     */
    public array $roles = [];
    /**
     * @readonly
     */
    public ?string $siteaccess = null;
    /**
     * @readonly
     */
    public ?string $language = null;

    /** @param list<string> $roles foreign roles, already mapped by the role map */
    public function __construct(?string $userId, ?string $login, array $roles = [], ?string $siteaccess = null, ?string $language = null)
    {
        $this->userId = $userId;
        $this->login = $login;
        $this->roles = $roles;
        $this->siteaccess = $siteaccess;
        $this->language = $language;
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
