<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Identity;

use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\SyncUsersCommand;
use Exponential\MultiKernel\Identity\AssertionVerifier;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\InMemoryNonceStore;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Identity\RoleMap;
use Exponential\MultiKernel\Identity\UserSourceInterface;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\ProxyKernelFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

/** MKB-R17: the role map, the link table (golden file) and what really goes over the wire. */
final class SyncUsersTest extends TestCase
{
    /**
     * @var mixed[]
     */
    private const MAP = ['ROLE_EXP_EDITOR' => 'editor', 'ROLE_EXP_ADMINISTRATOR' => ['administrator'], 'ROLE_EXP_MEMBER' => 'subscriber'];

    private static function users(): UserSourceInterface
    {
        return new class implements UserSourceInterface {
            public function users(): iterable
            {
                return [
                    ['id' => '62', 'login' => 'member1', 'roles' => ['ROLE_EXP_MEMBER'], 'enabled' => true],
                    ['id' => '14', 'login' => 'admin', 'roles' => ['ROLE_EXP_ADMINISTRATOR'], 'enabled' => true],
                    ['id' => '61', 'login' => 'editor1', 'roles' => ['ROLE_EXP_EDITOR', 'ROLE_EXP_MEMBER'], 'enabled' => true],
                    ['id' => '10', 'login' => 'anonymous', 'roles' => ['ROLE_EXP_ANONYMOUS'], 'enabled' => true],
                    ['id' => '70', 'login' => 'gone', 'roles' => ['ROLE_EXP_EDITOR'], 'enabled' => false],
                ];
            }
        };
    }

    public function testRoleMap(): void
    {
        self::assertSame(['editor', 'subscriber'], (new RoleMap(self::MAP))->apply(['ROLE_USER', 'ROLE_EXP_EDITOR', 'ROLE_EXP_MEMBER']));
        self::assertSame(['ROLE_USER'], (new RoleMap([]))->apply(['ROLE_USER']), 'no map: the roles as they are');
        self::assertTrue((new RoleMap(self::MAP))->identity(Identity::anonymous())->isAnonymous());
    }

    public function testTheLinkTableMatchesTheGoldenFile(): void
    {
        $dir = sys_get_temp_dir() . '/mkb-sync-' . bin2hex(random_bytes(4));
        $config = new ConfigFile($dir . '/config/packages/exponential_multi_kernel.yaml');
        $config->write(['instances' => ['blog' => ['kernel' => 'wordpress', 'version' => '6', 'mode' => 'proxy', 'identity' => ['mode' => 'assertion', 'role_map' => self::MAP]]]]);
        $app = new Application();
        $app->add(new SyncUsersCommand($config, self::users(), $dir));
        $tester = new CommandTester($app->find('exponential:kernel:sync-users'));
        self::assertSame(0, $tester->execute(['instance' => 'blog']));
        self::assertJsonFileEqualsJsonFile(__DIR__ . '/../../Fixtures/golden/sync-users-blog.json', $dir . '/var/multi-kernel/links/blog.json');
        self::assertSame('0640', substr(sprintf('%o', fileperms($dir . '/var/multi-kernel/links/blog.json')), -4));
        self::assertStringNotContainsString('gone', (string) file_get_contents($dir . '/var/multi-kernel/links/blog.json'), 'disabled users are left out');
        (new Filesystem())->remove($dir);
    }

    public function testTrafficCaptureCarriesOnlyTheMappedRolesAndNoPlatformCookie(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../Fixtures/capture-upstream.php']);
        $server->start();
        for ($i = 0; $i < 50 && false === ($c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)); ++$i) {
            usleep(100000);
        }
        $key = base64_encode(str_repeat('k', 32));
        $factory = new ProxyKernelFactory(new ForwardedHeaders(), static fn (Request $r): Identity => new Identity('61', 'editor1', ['ROLE_USER', 'ROLE_EXP_EDITOR', 'ROLE_EXP_MEMBER', 'ROLE_EXP_SECRET_GROUP']));
        $kernel = $factory->create('blog', ['kernel' => 'wordpress', 'public_base_url' => 'https://www.example.com/blog', 'transport' => ['type' => 'http', 'address' => 'http://127.0.0.1:' . $port], 'identity' => ['mode' => 'assertion', 'keys' => ['k1' => $key], 'role_map' => self::MAP]]);
        $request = Request::create('https://www.example.com/blog/hello', 'GET', [], ['eZSESSID' => 'platform-session', 'wordpress_logged_in_x' => 'wp']);
        $captured = json_decode((string) $kernel->handle($request)->getContent(), true);
        $server->stop(1);

        $headers = $captured['headers'];
        self::assertSame('wordpress_logged_in_x=wp', $headers['cookie'] ?? null, 'the platform session never travels');
        $claims = (new AssertionVerifier(new KeyRing(['k1' => str_repeat('k', 32)]), 'blog', new InMemoryNonceStore()))->verify($headers['x-exp-kernel-identity'], 'GET', '/blog/hello', '');
        self::assertSame(['editor', 'subscriber'], $claims['roles'], 'only mapped roles leave the platform');
        self::assertSame('editor1', $claims['login']);
        $wire = json_encode($headers);
        self::assertStringNotContainsString('SECRET_GROUP', (string) $wire);
        self::assertStringNotContainsString('platform-session', (string) $wire);
    }
}
