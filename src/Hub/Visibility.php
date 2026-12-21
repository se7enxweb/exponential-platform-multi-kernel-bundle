<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * MKB-R28: which summary visibilities a reader may see, from the reader's platform roles through
 * the role map (`exponential_multi_kernel.hub.visibility`). Anonymous readers see `public` only.
 * The platform's content roles arrive as ROLE_EXP_<IDENTIFIER> (PlatformRoles). On the platform
 * every visitor, the anonymous user too, holds ROLE_USER, so ROLE_USER grants nothing here.
 * PHP 7.4 syntax: every branch.
 */
final class Visibility
{
    public const DEFAULT_MAP = [
        'members' => ['ROLE_EXP_MEMBER', 'ROLE_EXP_EDITOR', 'ROLE_EXP_ADMINISTRATOR', 'ROLE_MEMBER', 'ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'editors' => ['ROLE_EXP_EDITOR', 'ROLE_EXP_ADMINISTRATOR', 'ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'private' => ['ROLE_EXP_ADMINISTRATOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
    ];

    /** @var array<string, list<string>> */
    private $map;

    /** @param array<string, list<string>> $map visibility => roles that see it */
    public function __construct(array $map = self::DEFAULT_MAP)
    {
        $this->map = $map;
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    public function allowed(array $roles): array
    {
        $out = ['public'];
        foreach ($this->map as $visibility => $grants) {
            if ([] !== array_intersect($roles, $grants)) {
                $out[] = (string) $visibility;
            }
        }

        return array_values(array_unique($out));
    }
}
