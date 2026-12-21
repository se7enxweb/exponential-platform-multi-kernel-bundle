<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

use Exponential\MultiKernel\Hub\PlatformRoles;
use Symfony\Component\HttpFoundation\Request;

/**
 * The identity the platform asserts to its upstreams (MKB-R14, R11): the signed-in reader's
 * login, the platform user id and roles (Symfony roles and the platform's content roles as
 * ROLE_EXP_<IDENTIFIER>), with the request's siteaccess and language. Anonymous when nobody is
 * signed in. The proxy runs before the firewall, so when the token storage is still empty the
 * token is read from the session, where the firewall keeps it (`_security_<context>`).
 * PHP 7.4 syntax: every branch.
 */
final class PlatformIdentityProvider
{
    /** @var mixed Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface */
    private $tokens;
    /** @var PlatformRoles|null */
    private $platformRoles;
    /** @var mixed Ibexa\Contracts\Core\Repository\Repository */
    private $repository;
    /** @var string */
    private $firewallContext;

    /**
     * @param mixed $tokens
     * @param mixed $repository
     */
    public function __construct($tokens = null, ?PlatformRoles $platformRoles = null, $repository = null, string $firewallContext = '')
    {
        $this->firewallContext = $firewallContext;
        $this->tokens = $tokens;
        $this->platformRoles = $platformRoles;
        $this->repository = $repository;
    }

    public function __invoke(Request $request): Identity
    {
        $siteaccess = $request->attributes->get('siteaccess');
        $siteaccessName = \is_object($siteaccess) && isset($siteaccess->name) ? (string) $siteaccess->name : (\is_string($siteaccess) ? $siteaccess : null);
        $language = $request->getLocale();
        /** @var mixed $tokens */
        $tokens = $this->tokens;
        $token = \is_object($tokens) && method_exists($tokens, 'getToken') ? $tokens->getToken() : null;
        $fromSession = false;
        if (null === $token && '' !== $this->firewallContext && $request->hasSession() && $request->hasPreviousSession()) {
            $session = $request->getSession();
            $serialized = $session->get('_security_' . $this->firewallContext);
            if (\is_string($serialized) && '' !== $serialized) {
                $token = @unserialize($serialized);
                $fromSession = \is_object($token);
            }
        }
        $login = null;
        if (\is_object($token) && method_exists($token, 'getUser')) {
            $user = $token->getUser();
            if (\is_object($user) && method_exists($user, 'getUserIdentifier')) {
                $login = (string) $user->getUserIdentifier();
            } elseif (\is_object($user) && method_exists($user, 'getUsername')) {
                $login = (string) $user->getUsername();
            }
        }
        if (null === $login || '' === $login || 'anon.' === $login) {
            return Identity::anonymous($siteaccessName, $language);
        }
        $roles = [];
        if (method_exists($token, 'getRoleNames')) {
            $roles = array_map('strval', $token->getRoleNames());
        } elseif (method_exists($token, 'getRoles')) {
            // Symfony 3.4 (platform 2.5): Role objects.
            foreach ($token->getRoles() as $role) {
                $roles[] = \is_object($role) && method_exists($role, 'getRole') ? (string) $role->getRole() : (string) $role;
            }
        }
        if (null !== $this->platformRoles && !$fromSession) {
            // Before the firewall the repository's current user is still the anonymous one.
            $roles = array_merge($roles, $this->platformRoles->names());
        }
        $userId = $login;
        $user = $token->getUser();
        /** @var mixed $repository */
        $repository = $this->repository;
        if ($fromSession) {
            // A token from the session is not refreshed yet: only its user reference is there.
            try {
                if (\is_object($user) && method_exists($user, 'getAPIUserReference')) {
                    $userId = (string) $user->getAPIUserReference()->getUserId();
                }
            } catch (\Throwable $e) {
                $userId = $login;
            }
        } elseif (\is_object($repository) && method_exists($repository, 'getPermissionResolver')) {
            try {
                $userId = (string) $repository->getPermissionResolver()->getCurrentUserReference()->getUserId();
            } catch (\Throwable $e) {
                $userId = $login;
            }
        }

        return new Identity($userId, $login, array_values(array_unique($roles)), $siteaccessName, $language);
    }
}
