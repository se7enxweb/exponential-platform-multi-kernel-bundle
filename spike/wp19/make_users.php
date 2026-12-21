<?php
// WP19 on a throwaway test host: throwaway readers in the throwaway platform database: an editor (Editors group)
// and a member (Members group). Passwords come from the environment, never from a file in a repo.
use App\Kernel;
require getenv('MKB_TEST_PROJECT') . '/vendor/autoload_runtime.php';
return function (array $context) {
    $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
    $kernel->boot();
    $repo = $kernel->getContainer()->get('ibexa.api.repository');
    $repo->getPermissionResolver()->setCurrentUserReference($repo->getUserService()->loadUserByLogin('admin'));
    $us = $repo->getUserService();
    $out = [];
    foreach (['mkbeditor' => 13, 'mkbmember' => 11] as $login => $groupId) {
        try {
            $us->loadUserByLogin($login);
            $out[$login] = 'exists';
            continue;
        } catch (\Throwable $e) {
        }
        $create = $us->newUserCreateStruct($login, $login . '@example.invalid', (string) getenv('MKB_READER_PASSWORD'), 'eng-GB');
        $create->setField('first_name', 'Throwaway');
        $create->setField('last_name', $login);
        $us->createUser($create, [$us->loadUserGroup($groupId)]);
        $out[$login] = 'created';
    }
    // The throwaway Members group gets the platform's Member role (a fresh install gives it none).
    $rs = $repo->getRoleService();
    $member = $rs->loadRoleByIdentifier('Member');
    $has = false;
    foreach ($rs->getRoleAssignmentsForUserGroup($us->loadUserGroup(11)) as $a) { $has = $has || 'Member' === $a->getRole()->identifier; }
    if (!$has) { $rs->assignRoleToUserGroup($member, $us->loadUserGroup(11)); }
    $roles = [];
    foreach ($repo->getRoleService()->getRoleAssignmentsForUserGroup($us->loadUserGroup(13)) as $a) { $roles[] = $a->getRole()->identifier; }
    $out['editors_group_roles'] = $roles;
    echo json_encode($out), "\n";
    return new class { public function run(): int { return 0; } };
};
