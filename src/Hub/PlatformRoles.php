<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * The reader's platform roles as role names for the visibility map (MKB-R28): the platform's
 * content roles of the current user (Administrator, Editor ... assigned directly or through a
 * user group) become `ROLE_EXP_<IDENTIFIER>` (ROLE_EXP_ADMINISTRATOR, ROLE_EXP_EDITOR), added to
 * the Symfony roles of the token. Reading one's own role assignments needs role/read, which
 * editors lack, so they are read with the repository's sudo(). Duck-typed over the platform's
 * repository, so the bundle does not depend on it. PHP 7.4 syntax: every branch.
 */
final class PlatformRoles
{
    /** @var mixed Ibexa\Contracts\Core\Repository\Repository */
    private $repository;

    /** @param mixed $repository the platform's content repository, or null */
    public function __construct($repository = null)
    {
        $this->repository = $repository;
    }

    /** @return list<string> the current user's role names */
    public function names(): array
    {
        /** @var mixed $repository */
        $repository = $this->repository;
        if (!\is_object($repository) || !method_exists($repository, 'getPermissionResolver')) {
            return [];
        }
        try {
            return $this->namesFor($repository->getPermissionResolver()->getCurrentUserReference()->getUserId());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The role names of one user (MKB-R17), read with the repository's sudo().
     *
     * @param int|string $userId
     *
     * @return list<string>
     */
    public function namesFor($userId): array
    {
        /** @var mixed $repository */
        $repository = $this->repository;
        if (!\is_object($repository) || !method_exists($repository, 'getPermissionResolver')) {
            return [];
        }
        // The platform's user ids are integers; a session or a link table carries them as strings.
        $userId = \is_string($userId) && ctype_digit($userId) ? (int) $userId : $userId;
        try {
            /** @var list<string> $names */
            $names = $repository->getPermissionResolver()->sudo(static function ($repo) use ($userId): array {
                $out = [];
                foreach ($repo->getRoleService()->getRoleAssignmentsForUser($repo->getUserService()->loadUser($userId), true) as $assignment) {
                    $out[] = self::roleName((string) $assignment->getRole()->identifier);
                }

                return array_values(array_unique($out));
            }, $repository);

            return $names;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function roleName(string $identifier): string
    {
        return 'ROLE_EXP_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $identifier));
    }
}
