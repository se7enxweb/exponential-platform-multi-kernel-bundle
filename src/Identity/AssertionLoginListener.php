<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Identity;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The target side of platform identity (MKB-R11, R14): when this platform is itself the upstream
 * of another platform, a verified `x-exp-kernel-identity` assertion signs the request in as the
 * asserted login for this request only (`exponential_multi_kernel.accept_identity`). Nothing is
 * written to a session; an assertion that fails verification is ignored, so the request stays
 * anonymous, and the reason is logged. Runs after the firewall. PHP 7.4 syntax: every branch.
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

    /**
     * @param mixed $repository
     * @param mixed $tokens
     * @param mixed $users
     * @param mixed $logger
     */
    public function __construct(AssertionVerifier $verifier, $repository = null, $tokens = null, $users = null, $logger = null)
    {
        $this->verifier = $verifier;
        $this->repository = $repository;
        $this->tokens = $tokens;
        $this->users = $users;
        $this->logger = $logger;
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 7]];
    }

    /** @param \Symfony\Component\HttpKernel\Event\RequestEvent $event */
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
        /** @var mixed $repository */
        $repository = $this->repository;
        try {
            if (\is_object($repository) && method_exists($repository, 'getUserService')) {
                $user = $repository->getUserService()->loadUserByLogin($login);
                $repository->getPermissionResolver()->setCurrentUserReference($user);
            }
            /** @var mixed $users */
            $users = $this->users;
            /** @var mixed $tokens */
            $tokens = $this->tokens;
            if (\is_object($users) && \is_object($tokens) && method_exists($tokens, 'setToken')) {
                $securityUser = method_exists($users, 'loadUserByIdentifier') ? $users->loadUserByIdentifier($login) : $users->loadUserByUsername($login);
                $class = 'Symfony\\Component\\Security\\Core\\Authentication\\Token\\UsernamePasswordToken';
                $roles = $securityUser->getRoles();
                $tokens->setToken((new \ReflectionClass($class))->getConstructor()->getNumberOfParameters() >= 4
                    ? new $class($securityUser, null, 'exp_mkb_assertion', $roles)
                    : new $class($securityUser, 'exp_mkb_assertion', $roles));
            }
            $request->attributes->set('_exp_mkb_identity', $login);
        } catch (\Throwable $e) {
            $this->log(sprintf('Identity assertion for "%s" not applied: %s', $login, $e->getMessage()));
        }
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
