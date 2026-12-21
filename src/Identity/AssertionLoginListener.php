<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The target side of platform identity (MKB-R11, R14): when this platform is itself the upstream
 * of another platform, a verified `x-exp-kernel-identity` assertion signs the request in as the
 * asserted login for this request only (`exponential_multi_kernel.accept_identity`). It runs just
 * before the firewall: with a firewall context configured, the token is placed in the session
 * where the firewall reads it, and the session gets its previous value back when the response
 * leaves, so the sign-in never outlives the request. An assertion that fails verification is
 * ignored, so the request stays anonymous, and the reason is logged. PHP 7.4 syntax: every branch.
 */
final class AssertionLoginListener implements EventSubscriberInterface
{
    public const HEADER = 'x-exp-kernel-identity';

    /** @var AssertionVerifier */
    private $verifier;
    /** @var mixed Ibexa\Contracts\Core\Repository\Repository */
    private $repository;
    /** @var mixed TokenStorageInterface */
    private $tokens;
    /** @var mixed UserProviderInterface */
    private $users;
    /** @var mixed Psr\Log\LoggerInterface */
    private $logger;
    /** @var string the firewall context whose session key carries the token ("" = token storage only) */
    private $firewallContext;

    /**
     * @param mixed $repository
     * @param mixed $tokens
     * @param mixed $users
     * @param mixed $logger
     */
    public function __construct(AssertionVerifier $verifier, $repository = null, $tokens = null, $users = null, $logger = null, string $firewallContext = '')
    {
        $this->firewallContext = $firewallContext;
        $this->verifier = $verifier;
        $this->repository = $repository;
        $this->tokens = $tokens;
        $this->users = $users;
        $this->logger = $logger;
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function getSubscribedEvents(): array
    {
        // After the router (32) and the session (128), before the firewall (8).
        return [KernelEvents::REQUEST => ['onKernelRequest', 9], KernelEvents::RESPONSE => ['onKernelResponse', -2048]];
    }

    /** @param \Symfony\Component\HttpKernel\Event\GetResponseEvent $event */
    public function onKernelRequest($event): void
    {
        $request = $event->getRequest();
        $assertion = $request->headers->get(self::HEADER);
        if (!\is_string($assertion) || '' === $assertion) {
            return;
        }
        try {
            $claims = $this->verifier->verify($assertion, $request->getMethod(), $request->getPathInfo(), (string) $request->getContent());
        } catch (InvalidAssertionException $e) {
            $this->log('Identity assertion refused: ' . $e->getMessage());

            return;
        }
        $login = $claims['login'] ?? null;
        if (!\is_string($login) || '' === $login) {
            return;
        }
        try {
            $token = $this->signIn($login);
            $request->attributes->set('_exp_mkb_identity', $login);
            if (null !== $token && '' !== $this->firewallContext && $request->hasSession()) {
                $key = '_security_' . $this->firewallContext;
                $session = $request->getSession();
                if (null === $session) {
                    return;
                }
                $request->attributes->set('_exp_mkb_session_restore', [$key, $session->has($key) ? $session->get($key) : null]);
                $session->set($key, serialize($token));
                // The firewall reads a session only when the request brought one (hasPreviousSession()).
                if (!$request->hasPreviousSession()) {
                    $session->start();
                    $request->cookies->set($session->getName(), $session->getId());
                }
            }
        } catch (\Throwable $e) {
            $this->log(sprintf('Identity assertion for "%s" not applied: %s', $login, $e->getMessage()));
        }
    }

    /**
     * @param mixed $object
     * @param mixed ...$args
     *
     * @return mixed
     */
    private static function call($object, string $method, ...$args)
    {
        return \is_object($object) && method_exists($object, $method) ? $object->{$method}(...$args) : null;
    }

    /** @param \Symfony\Component\HttpKernel\Event\FilterResponseEvent $event */
    public function onKernelResponse($event): void
    {
        $request = $event->getRequest();
        $restore = $request->attributes->get('_exp_mkb_session_restore');
        if (!\is_array($restore) || !$request->hasSession()) {
            return;
        }
        [$key, $previous] = $restore;
        $session = $request->getSession();
        if (null === $session) {
            return;
        }
        if (null === $previous) {
            $session->remove((string) $key);
        } else {
            $session->set((string) $key, $previous);
        }
    }

    /** @return object|null the token, when one was made */
    private function signIn(string $login)
    {
        $repository = $this->repository;
        if (\is_object($repository) && method_exists($repository, 'getUserService')) {
            $user = self::call($repository->getUserService(), 'loadUserByLogin', $login);
            self::call(self::call($repository, 'getPermissionResolver'), 'setCurrentUserReference', $user);
        }
        $users = $this->users;
        $tokens = $this->tokens;
        if (!\is_object($users) || !\is_object($tokens)) {
            return null;
        }
        $securityUser = method_exists($users, 'loadUserByIdentifier') ? $users->loadUserByIdentifier($login) : self::call($users, 'loadUserByUsername', $login);
        $roles = (array) self::call($securityUser, 'getRoles');
        $class = '\\Symfony\\Component\\Security\\Core\\Authentication\\Token\\UsernamePasswordToken';
        if (!class_exists($class)) {
            return null;
        }
        $constructor = (new \ReflectionClass($class))->getConstructor();
        // Symfony 3.4 and 5.4: (user, credentials, firewall, roles); 6 and later: (user, firewall, roles).
        if (null === $constructor) {
            return null;
        }
        $token = $constructor->getNumberOfParameters() >= 4
            ? $constructor->getDeclaringClass()->newInstance($securityUser, null, 'exp_mkb_assertion', $roles)
            : $constructor->getDeclaringClass()->newInstance($securityUser, 'exp_mkb_assertion', $roles);
        self::call($tokens, 'setToken', $token);

        return $token;
    }

    private function log(string $message): void
    {
        /** @var mixed $logger */
        $logger = $this->logger;
        if (\is_object($logger) && method_exists($logger, 'warning')) {
            $logger->warning($message);
        }
    }
}
