<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

/**
 * The platform's users for kernel:sync-users (MKB-R17): id, login and role names only.
 * PHP 7.4 syntax: every branch.
 */
interface UserSourceInterface
{
    /** @return iterable<array{id: string, login: string, roles: list<string>, enabled: bool}> */
    public function users(): iterable;
}
