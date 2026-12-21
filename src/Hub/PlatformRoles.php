<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Hub;

/**
 * The reader's platform roles as role names for the visibility map (MKB-R28): the platform's
 * content roles of the current user (Administrator, Editor ... assigned directly or through a
 * user group) become `ROLE_EXP_<IDENTIFIER>` (ROLE_EXP_ADMINISTRATOR, ROLE_EXP_EDITOR), added to
 * the Symfony roles of the token. Duck-typed over the platform's permission resolver, user and
 * role services, so the bundle does not depend on them. PHP 7.4 syntax: every branch.
 */
final class PlatformRoles
{
    /** @var object|null */
    private $permissions;
    /** @var object|null */
    private $users;
    /** @var object|null */
    private $roles;

    /**
     * @param object|null $permissions Ibexa\Contracts\Core\Repository\PermissionResolver
     * @param object|null $users       Ibexa\Contracts\Core\Repository\UserService
     * @param object|null $roles       Ibexa\Contracts\Core\Repository\RoleService
     */
    public function __construct($permissions = null, $users = null, $roles = null)
    {
        $this->permissions = $permissions;
        $this->users = $users;
        $this->roles = $roles;
    }

    /** @return list<string> */
    public function names(): array
    {
        if (!\is_object($this->permissions) || !\is_object($this->users) || !\is_object($this->roles)) {
            return [];
        }
        $out = [];
        try {
            $userId = $this->permissions->getCurrentUserReference()->getUserId();
            $user = $this->users->loadUser($userId);
            $assignments = iterator_to_array($this->roles->getRoleAssignmentsForUser($user, true), false);
            foreach ($assignments as $assignment) {
                $identifier = (string) $assignment->getRole()->identifier;
                $out[] = 'ROLE_EXP_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $identifier));
            }
        } catch (\Throwable $e) {
            // The anonymous user, or the reader may not read role assignments: no extra roles.
            return $this->sudo();
        }

        return array_values(array_unique($out));
    }

    /**
     * Reading one's own role assignments needs role/read, which editors lack: read them as the
     * repository itself when the platform offers sudo().
     *
     * @return list<string>
     */
    private function sudo(): array
    {
        if (!method_exists((object) $this->permissions, 'sudo')) {
            return [];
        }
        $users = $this->users;
        $roles = $this->roles;
        $permissions = $this->permissions;
        try {
            $userId = $permissions->getCurrentUserReference()->getUserId();

            /** @var list<string> $names */
            $names = $permissions->sudo(static function () use ($users, $roles, $userId): array {
                $out = [];
                foreach ($roles->getRoleAssignmentsForUser($users->loadUser($userId), true) as $assignment) {
                    $out[] = 'ROLE_EXP_' . strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', (string) $assignment->getRole()->identifier));
                }

                return array_values(array_unique($out));
            }, null);

            return $names;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
