<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Tests\Unit\Hub;

use Exponential\MultiKernel\Cache\PurgeDispatcher;
use Exponential\MultiKernel\Hub\FeedImporter;
use Exponential\MultiKernel\Hub\HubListener;
use Exponential\MultiKernel\Hub\MenuProvider;
use Exponential\MultiKernel\Hub\PlatformSearchInterface;
use Exponential\MultiKernel\Hub\Summary;
use Exponential\MultiKernel\Hub\SummaryStore;
use Exponential\MultiKernel\Hub\Visibility;
use Exponential\MultiKernel\Webhook\CloudEventVerifier;
use Exponential\MultiKernel\Webhook\FileEventStore;
use Exponential\MultiKernel\Webhook\WebhookListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** MKB-R25 to R28: summaries in, REST and GraphQL out, unified search, the menu contract, visibilities. */
final class HubTest extends TestCase
{
    private SummaryStore $store;
    private string $dir;

    protected function setUp(): void
    {
        $this->store = new SummaryStore(null, new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
        $this->store->install();
        $this->store->install();
        $this->dir = sys_get_temp_dir() . '/mkb-hub-' . bin2hex(random_bytes(4));
        foreach ([
            ['id' => 'p1', 'type' => 'post', 'title' => 'Public post about cats', 'url' => 'https://www.example.com/blog/p1', 'language' => 'eng-GB', 'summary' => 'Cats', 'tags' => ['cats'], 'visibility' => 'public', 'updated' => '2026-12-01T10:00:00Z'],
            ['id' => 'm1', 'type' => 'post', 'title' => 'Members post about dogs', 'url' => 'https://www.example.com/blog/m1', 'visibility' => 'members', 'updated' => '2026-12-02T10:00:00Z'],
            ['id' => 'e1', 'type' => 'draft', 'title' => 'Editors draft about cats', 'url' => 'https://www.example.com/blog/e1', 'visibility' => 'editors', 'updated' => '2026-12-03T10:00:00Z'],
            ['id' => 'x1', 'type' => 'note', 'title' => 'Admin note', 'url' => 'https://www.example.com/blog/x1', 'visibility' => 'private', 'updated' => '2026-12-04T10:00:00Z'],
        ] as $row) {
            $this->store->upsert(Summary::fromArray('blog', $row));
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function hub(?PlatformSearchInterface $search = null): HubListener
    {
        return new HubListener($this->store, new Visibility(), new MenuProvider([
            ['title' => 'Home', 'url' => '/'],
            ['title' => 'Blog', 'url' => '/blog', 'children' => [['title' => 'Drafts', 'url' => '/blog/drafts', 'visibility' => 'editors']]],
            ['title' => 'Admin', 'url' => '/admin', 'visibility' => 'private'],
        ]), $search);
    }

    /** @return array<string, mixed> */
    private function get(HubListener $hub, string $route, array $roles, array $query = []): array
    {
        $response = $hub->answer(Request::create('https://www.example.com/_exp_mkb/' . $route, 'GET', $query), $route, $roles);
        self::assertNotNull($response);

        return ['status' => $response->getStatusCode(), 'body' => $response->getContent(), 'response' => $response];
    }

    public function testVisibilityByRole(): void
    {
        $hub = $this->hub();
        $ids = fn (array $roles): array => array_column(json_decode((string) $this->get($hub, 'summaries', $roles)['body'], true)['items'], 'id');
        self::assertSame(['p1'], $ids([]), 'anonymous');
        self::assertSame(['p1'], $ids(['ROLE_USER']), 'the platform\'s anonymous user holds ROLE_USER too');
        self::assertSame(['e1', 'm1', 'p1'], $ids(['ROLE_USER', 'ROLE_EXP_EDITOR']), 'editor');
        self::assertSame(['x1', 'e1', 'm1', 'p1'], $ids(['ROLE_USER', 'ROLE_EXP_ADMINISTRATOR']), 'admin');
        self::assertSame(404, $this->get($hub, 'summaries/blog/m1', [])['status'], 'a members summary is not there for anonymous readers');
        $one = $this->get($hub, 'summaries/blog/m1', ['ROLE_EXP_MEMBER']);
        self::assertSame('Members post about dogs', json_decode((string) $one['body'], true)['title']);
        self::assertStringContainsString('private', (string) $one['response']->headers->get('cache-control'), 'role-dependent answers stay private');
        self::assertStringContainsString('public', (string) $this->get($hub, 'summaries', [])['response']->headers->get('cache-control'));
    }

    public function testFiltersAndSearch(): void
    {
        $hub = $this->hub(new class implements PlatformSearchInterface {
            public function search(string $text, array $roles, int $limit): array
            {
                return [['title' => 'Platform article about cats', 'url' => 'https://www.example.com/articles/cats', 'summary' => '', 'updated' => '2026-12-05T10:00:00Z']];
            }
        });
        self::assertSame(['p1'], array_column(json_decode((string) $this->get($hub, 'summaries', [], ['q' => 'cats'])['body'], true)['items'], 'id'));
        self::assertSame(['e1'], array_column(json_decode((string) $this->get($hub, 'summaries', ['ROLE_EDITOR'], ['type' => 'draft'])['body'], true)['items'], 'id'));
        $results = json_decode((string) $this->get($hub, 'search', ['ROLE_EDITOR'], ['q' => 'cats'])['body'], true)['items'];
        self::assertSame(['platform', 'blog', 'blog'], array_column($results, 'source'), 'platform and foreign results in one list');
        self::assertSame('https://www.example.com/articles/cats', $results[0]['url']);
        self::assertSame(['platform', 'blog'], array_column(json_decode((string) $this->get($hub, 'search', [], ['q' => 'cats'])['body'], true)['items'], 'source'), 'anonymous: no editors draft');
    }

    public function testMenuContract(): void
    {
        $hub = $this->hub();
        $anonymous = json_decode((string) $this->get($hub, 'menu.json', [])['body'], true)['items'];
        self::assertSame(['Home', 'Blog'], array_column($anonymous, 'title'));
        self::assertSame([], $anonymous[1]['children']);
        $html = $this->get($hub, 'menu.html', ['ROLE_ADMIN']);
        self::assertStringContainsString('<a href="/blog/drafts">Drafts</a>', (string) $html['body']);
        self::assertStringContainsString('<a href="/admin">Admin</a>', (string) $html['body']);
        self::assertStringContainsString(MenuProvider::TAG, (string) $html['response']->headers->get('xkey'), 'a purge of exp-mkb:menu reaches every page that embeds it');
    }

    public function testGraphqlAndPublishedSchemas(): void
    {
        $hub = $this->hub();
        $request = Request::create('https://www.example.com/_exp_mkb/graphql', 'POST', [], [], [], [], (string) json_encode(['query' => '{ summaries(type: "post") { id title visibility } menu { title } summary(instance: "blog", id: "m1") { title } }']));
        $result = json_decode((string) $hub->answer($request, 'graphql', [])->getContent(), true);
        self::assertSame([['id' => 'p1', 'title' => 'Public post about cats', 'visibility' => 'public']], $result['data']['summaries']);
        self::assertNull($result['data']['summary'], 'not visible to anonymous readers');
        self::assertSame(['Home', 'Blog'], array_column($result['data']['menu'], 'title'));
        $openapi = json_decode((string) $this->get($hub, 'openapi.json', [])['body'], true);
        self::assertSame('3.1.0', $openapi['openapi']);
        self::assertArrayHasKey('/_exp_mkb/summaries', $openapi['paths']);
        self::assertStringContainsString('type Summary', (string) $this->get($hub, 'schema.graphql', [])['body']);
    }

    public function testFeedsAtomAndJson(): void
    {
        $importer = new FeedImporter($this->store);
        $atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom" xml:lang="eng-GB"><entry><id>a1</id><title>Atom one</title><link href="https://wiki.example.com/a1"/><updated>2026-12-10T00:00:00Z</updated><category term="howto"/><summary>First</summary></entry><entry><id>a2</id><title>No link</title></entry></feed>';
        $r = $importer->import('wiki', $atom, 'page');
        self::assertSame(1, $r['imported']);
        self::assertCount(1, $r['skipped']);
        self::assertSame(['howto'], ($nullsafeVariable1 = $this->store->get('wiki', 'a1')) ? $nullsafeVariable1->tags : null);
        $json = (string) json_encode(['version' => 'https://jsonfeed.org/version/1.1', 'items' => [['id' => 'j1', 'title' => 'JSON one', 'url' => 'https://wiki.example.com/j1', 'date_modified' => '2026-12-11T00:00:00Z']]]);
        $r = $importer->import('wiki', $json, 'page', 'public', true);
        self::assertSame(['imported' => 1, 'skipped' => [], 'removed' => 1], $r, 'a1 left the feed and is pruned');
        self::assertNull($this->store->get('wiki', 'a1'));
    }

    public function testSignedSummaryEventsUpsertAndDelete(): void
    {
        $listener = new WebhookListener(new CloudEventVerifier(new FileEventStore($this->dir)), new PurgeDispatcher([]), ['shop' => 's3cret'], '/_exp_mkb/events', $this->store);
        $send = function (array $event) use ($listener): array {
            $body = (string) json_encode($event + ['specversion' => '1.0', 'source' => 'https://shop.internal']);
            $request = Request::create('https://www.example.com/_exp_mkb/events/shop', 'POST', [], [], [], [], $body);
            $request->headers->set('x-exp-mkb-signature', CloudEventVerifier::sign('s3cret', $body, time()));
            $e = new GetResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MASTER_REQUEST);
            $listener->onKernelRequest($e);

            return [($nullsafeVariable2 = $e->getResponse()) ? $nullsafeVariable2->getStatusCode() : null, json_decode((string) (($nullsafeVariable3 = $e->getResponse()) ? $nullsafeVariable3->getContent() : null), true)];
        };
        [$status] = $send(['type' => CloudEventVerifier::TYPE_SUMMARY_UPSERT, 'id' => 'ev1', 'data' => ['id' => 'prod-7', 'type' => 'product', 'title' => 'Red shoes', 'url' => 'https://shop.example.com/p/7', 'visibility' => 'public']]);
        self::assertSame(202, $status);
        self::assertSame('Red shoes', ($nullsafeVariable4 = $this->store->get('shop', 'prod-7')) ? $nullsafeVariable4->title : null, 'queryable at once');
        [$status, $body] = $send(['type' => CloudEventVerifier::TYPE_SUMMARY_UPSERT, 'id' => 'ev2', 'data' => ['id' => 'bad', 'type' => 'product', 'title' => 'No URL']]);
        self::assertSame(400, $status);
        self::assertStringContainsString('url is required', $body['error']);
        [$status] = $send(['type' => CloudEventVerifier::TYPE_SUMMARY_DELETE, 'id' => 'ev3', 'data' => ['id' => 'prod-7']]);
        self::assertSame(202, $status);
        self::assertNull($this->store->get('shop', 'prod-7'), 'a delete event removes it');
    }

    public function testDatabaseUrls(): void
    {
        $file = sys_get_temp_dir() . '/mkb-hub-' . bin2hex(random_bytes(4)) . '.sqlite';
        $store = new SummaryStore('sqlite://' . $file);
        $store->install();
        $store->upsert(Summary::fromArray('x', ['id' => '1', 'type' => 't', 'title' => 'T', 'url' => 'https://x/1']));
        self::assertSame('T', ($nullsafeVariable5 = $store->get('x', '1')) ? $nullsafeVariable5->title : null);
        unlink($file);
        $this->expectException(\InvalidArgumentException::class);
        SummaryStore::connect('ftp://x/y');
    }

    public function testPlatformRolesBecomeRoleNames(): void
    {
        $repository = new class {
            public function getPermissionResolver(): object
            {
                return new class {
                    public function getCurrentUserReference(): object
                    {
                        return new class {
                            public function getUserId(): int
                            {
                                return 14;
                            }
                        };
                    }

                    /**
                     * @return mixed
                     */
                    public function sudo(callable $fn, object $repository)
                    {
                        return $fn($repository);
                    }
                };
            }

            public function getUserService(): object
            {
                return new class {
                    public function loadUser(int $id): object
                    {
                        return (object) ['id' => $id];
                    }
                };
            }

            public function getRoleService(): object
            {
                return new class {
                    /** @return list<object> */
                    public function getRoleAssignmentsForUser(object $user, bool $inherited): array
                    {
                        $role = static fn (string $id): object => new class($id) {
                            private string $id;

                            public function __construct(string $id)
                            {
                                $this->id = $id;
                            }

                            public function getRole(): object
                            {
                                return (object) ['identifier' => $this->id];
                            }
                        };

                        return [$role('Editor'), $role('Member area'), $role('Editor')];
                    }
                };
            }
        };
        self::assertSame(['ROLE_EXP_EDITOR', 'ROLE_EXP_MEMBER_AREA'], (new \Exponential\MultiKernel\Hub\PlatformRoles($repository))->names());
        self::assertSame([], (new \Exponential\MultiKernel\Hub\PlatformRoles())->names(), 'no platform: no extra roles');
        self::assertSame([], (new \Exponential\MultiKernel\Hub\PlatformContentSearch())->search('cats', [], 5), 'no platform: no platform results');
        self::assertSame(['public', 'members', 'editors'], (new Visibility())->allowed(['ROLE_USER', 'ROLE_EXP_EDITOR']));
    }
}
