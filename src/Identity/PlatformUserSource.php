<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

use Exponential\MultiKernel\Hub\PlatformRoles;

/**
 * The platform's users (MKB-R17): every user of the user group tree under the root user group,
 * read with the repository's sudo(), with their content roles as ROLE_EXP_<IDENTIFIER>. Duck-typed
 * over the repository, so the bundle does not depend on it. PHP 7.4 syntax: every branch.
 */
final class PlatformUserSource implements UserSourceInterface
{
    /** @var mixed */
    private $repository;
    /** @var PlatformRoles */
    private $roles;
    /** @var int */
    private $rootGroupId;

    /** @param mixed $repository */
    public function __construct($repository, ?PlatformRoles $roles = null, int $rootGroupId = 4)
    {
        $this->repository = $repository;
        $this->roles = $roles ?? new PlatformRoles($repository);
        $this->rootGroupId = $rootGroupId;
    }

    public function users(): iterable
    {
        /** @var mixed $repository */
        $repository = $this->repository;
        if (!\is_object($repository) || !method_exists($repository, 'getPermissionResolver')) {
            return [];
        }
        $root = $this->rootGroupId;
        /** @var array<string, array{id: string, login: string, enabled: bool}> $users */
        $users = $repository->getPermissionResolver()->sudo(static function ($repo) use ($root): array {
            $service = $repo->getUserService();
            $out = [];
            $queue = [$service->loadUserGroup($root)];
            $seen = [];
            while ([] !== $queue) {
                $group = array_shift($queue);
                $gid = (string) $group->id;
                if (isset($seen[$gid])) {
                    continue;
                }
                $seen[$gid] = true;
                for ($offset = 0; ; $offset += 100) {
                    $batch = $service->loadUsersOfUserGroup($group, $offset, 100);
                    foreach ($batch as $user) {
                        $out[(string) $user->id] = ['id' => (string) $user->id, 'login' => (string) $user->login, 'enabled' => (bool) $user->enabled];
                    }
                    if (\count($batch) < 100) {
                        break;
                    }
                }
                foreach ($service->loadSubUserGroups($group) as $sub) {
                    $queue[] = $sub;
                }
            }

            return $out;
        }, $repository);
        ksort($users, SORT_NATURAL);
        $list = [];
        foreach ($users as $u) {
            $list[] = $u + ['roles' => $this->roles->namesFor($u['id'])];
        }

        return $list;
    }
}
