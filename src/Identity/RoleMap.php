<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/**
 * MKB-R17: the platform's roles as an upstream's roles (`identity.role_map` of an instance):
 * platform role => one or more upstream roles, e.g. ROLE_EXP_EDITOR => editor. With a map, only
 * mapped roles leave the platform; without one, the roles go as they are.
 * PHP 7.4 syntax: every branch.
 */
final class RoleMap
{
    /** @var array<string, list<string>> */
    private $map;

    /** @param array<string, string|list<string>> $map */
    public function __construct(array $map)
    {
        $this->map = [];
        foreach ($map as $from => $to) {
            $this->map[(string) $from] = array_values(array_map('strval', (array) $to));
        }
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    public function apply(array $roles): array
    {
        if ([] === $this->map) {
            return $roles;
        }
        $out = [];
        foreach ($roles as $role) {
            foreach ($this->map[$role] ?? [] as $mapped) {
                $out[$mapped] = true;
            }
        }

        return array_keys($out);
    }

    public function identity(Identity $identity): Identity
    {
        if ($identity->isAnonymous()) {
            return $identity;
        }

        return new Identity($identity->userId, $identity->login, $this->apply($identity->roles), $identity->siteaccess, $identity->language);
    }
}
