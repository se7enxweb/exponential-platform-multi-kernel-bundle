<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Identity;

use Exponential\MultiKernel\Identity\AssertionLoginListener;
use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\AssertionVerifier;
use Exponential\MultiKernel\Identity\InMemoryNonceStore;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Identity\PlatformIdentityProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\FilterResponseEvent;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Core\User\User as InMemoryUser;

/** MKB-R11, R14: the platform asserts its signed-in reader to an upstream platform, which signs that login in for the request. */
final class PlatformIdentityTest extends TestCase
{
    public function testAnonymousAndSignedInReaders(): void
    {
        $tokens = new TokenStorage();
        $provider = new PlatformIdentityProvider($tokens);
        $request = Request::create('https://www.example.com/news');
        self::assertTrue($provider($request)->isAnonymous());
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('editor1', null, ['ROLE_USER', 'ROLE_EDITOR']), null, 'main', ['ROLE_USER', 'ROLE_EDITOR']));
        $identity = $provider($request);
        self::assertSame('editor1', $identity->login);
        self::assertSame('editor1', $identity->userId, 'without the platform repository, the login is the id');
        self::assertSame(['ROLE_USER', 'ROLE_EDITOR'], $identity->roles);
    }

    public function testTheTargetSignsTheAssertedLoginIn(): void
    {
        $keys = new KeyRing(['k1' => str_repeat('s', 32)]);
        $hostTokens = new TokenStorage();
        $hostTokens->setToken(new UsernamePasswordToken(new InMemoryUser('editor1', null, ['ROLE_USER']), null, 'main', ['ROLE_USER']));
        $identity = (new PlatformIdentityProvider($hostTokens))(Request::create('https://www.example.com/'));
        $assertion = (new AssertionSigner($keys))->sign($identity, 'platform6', 'GET', '/news', '', 'cid-1');

        $targetTokens = new TokenStorage();
        $users = new InMemoryUserProvider(['editor1' => ['password' => null, 'roles' => ['ROLE_USER', 'ROLE_EDITOR']]]);
        $listener = new AssertionLoginListener(new AssertionVerifier($keys, 'platform6', new InMemoryNonceStore()), null, $targetTokens, $users);
        $send = function (string $path, string $assertion) use ($listener): Request {
            $request = Request::create('http://platform6.internal' . $path);
            $request->headers->set(AssertionLoginListener::HEADER, $assertion);
            $listener->onKernelRequest(new GetResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MASTER_REQUEST));

            return $request;
        };
        $send('/other', $assertion);
        self::assertNull($targetTokens->getToken(), 'an assertion for another path is refused');
        $request = $send('/news', $assertion);
        self::assertSame('editor1', $request->attributes->get('_exp_mkb_identity'));
        self::assertSame('editor1', ($nullsafeVariable1 = $targetTokens->getToken()) ? $nullsafeVariable1->getUsername() : null);
        self::assertContains('ROLE_EDITOR', (($nullsafeVariable2 = $targetTokens->getToken()) ? array_map(static function ($r): string { return $r->getRole(); }, $nullsafeVariable2->getRoles()) : null) ?? [], 'the target\'s own roles for that login');
        $targetTokens->setToken(null);
        $send('/news', $assertion);
        self::assertNull($targetTokens->getToken(), 'a replayed assertion is refused');
    }

    public function testTheTokenReachesTheFirewallForThisRequestOnly(): void
    {
        $keys = new KeyRing(['k1' => str_repeat('s', 32)]);
        $assertion = (new AssertionSigner($keys))->sign(new \Exponential\MultiKernel\Identity\Identity('14', 'editor1'), 'platform6', 'GET', '/news', '', 'cid-2');
        $users = new InMemoryUserProvider(['editor1' => ['password' => null, 'roles' => ['ROLE_USER']]]);
        $listener = new AssertionLoginListener(new AssertionVerifier($keys, 'platform6', new InMemoryNonceStore()), null, new TokenStorage(), $users, null, 'ibexa');
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_ibexa', 'previous');
        $request = Request::create('http://platform6.internal/news');
        $request->setSession($session);
        $request->headers->set(AssertionLoginListener::HEADER, $assertion);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onKernelRequest(new GetResponseEvent($kernel, $request, HttpKernelInterface::MASTER_REQUEST));
        $token = unserialize((string) $session->get('_security_ibexa'));
        self::assertSame('editor1', $token->getUsername(), 'the firewall finds the asserted login in the session');
        $listener->onKernelResponse(new FilterResponseEvent($kernel, $request, HttpKernelInterface::MASTER_REQUEST, new Response()));
        self::assertSame('previous', $session->get('_security_ibexa'), 'and the session gets its own value back');
    }

    public function testBeforeTheFirewallTheReaderComesFromTheSession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_ibexa', serialize(new UsernamePasswordToken(new InMemoryUser('editor1', null, ['ROLE_USER']), 'ibexa', ['ROLE_USER'])));
        $request = Request::create('https://www.example.com/news', 'GET', [], [$session->getName() => 'x']);
        $request->setSession($session);
        $identity = (new PlatformIdentityProvider(new TokenStorage(), null, null, 'ibexa'))($request);
        self::assertSame('editor1', $identity->login);
        self::assertTrue((new PlatformIdentityProvider(new TokenStorage(), null, null, 'ibexa'))(Request::create('https://www.example.com/news'))->isAnonymous(), 'no session cookie: anonymous');
    }
}
