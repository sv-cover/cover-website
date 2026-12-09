<?php

namespace App\Tests\GoogleGroups;

use App\Bridge\GoogleGroups;
use App\DataIter\DataIterMailinglist;
use App\DataModel\DataModelMailinglist;
use App\Exception\GoogleGroupsException;
use App\Utils\GoogleGroupsSync;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tests the Google Groups sync against a fake Directory API, so no Google
 * account is needed.
 */
class GoogleGroupsSyncTest extends TestCase
{
    private static string $credentialsPath;

    /** @var array<int, array{method: string, url: string, body: ?string}> */
    private array $requests = [];

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        self::$credentialsPath = tempnam(sys_get_temp_dir(), 'google-credentials');
        file_put_contents(self::$credentialsPath, json_encode([
            'client_email' => 'website@test-project.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        unlink(self::$credentialsPath);
    }

    /**
     * @param array<string, array{0: int, 1: array}> $routes "METHOD path" => [status, body]
     */
    private function createGroups(array $routes, string $domains = ''): GoogleGroups
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($routes) {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? null];

            if (str_starts_with($url, 'https://oauth2.googleapis.com/token'))
                return new MockResponse(json_encode(['access_token' => 'token', 'expires_in' => 3600]));

            $path = substr(parse_url($url, PHP_URL_PATH), strlen('/admin/directory/v1/'));
            [$status, $body] = $routes[$method . ' ' . urldecode($path)] ?? [404, ['error' => ['message' => 'Not Found']]];
            return new MockResponse(json_encode($body), ['http_code' => $status]);
        });

        return new GoogleGroups(new ArrayAdapter(), $client, self::$credentialsPath, 'admin@test.example', $domains);
    }

    private function createList(array $emails, string $address = 'list@test.example'): DataIterMailinglist
    {
        $list = $this->createMock(DataIterMailinglist::class);
        $list->method('offsetGet')->willReturnCallback(fn($field) => $field === 'adres' ? $address : null);
        $list->method('get_subscriptions')->willReturn(array_map(fn($email) => ['email' => $email], $emails));
        return $list;
    }

    private function createSync(GoogleGroups $groups): GoogleGroupsSync
    {
        return new GoogleGroupsSync($groups, new NullLogger(), $this->createMock(DataModelMailinglist::class));
    }

    private function apiRequests(string $method): array
    {
        return array_values(array_filter(
            $this->requests,
            fn($r) => $r['method'] === $method && str_contains($r['url'], 'admin.googleapis.com')
        ));
    }

    public function testPlanComparesMembersAndLeavesManagersAlone(): void
    {
        $groups = $this->createGroups([
            'GET groups/list@test.example' => [200, ['email' => 'list@test.example']],
            'GET groups/list@test.example/members' => [200, ['members' => [
                ['email' => 'keep@example.com', 'role' => 'MEMBER', 'type' => 'USER'],
                ['email' => 'Old@Example.com', 'role' => 'MEMBER', 'type' => 'USER'],
                ['email' => 'owner@test.example', 'role' => 'OWNER', 'type' => 'USER'],
                ['role' => 'MEMBER', 'type' => 'CUSTOMER'],
            ]]],
        ]);

        // owner@ is subscribed too, but is already in the group as owner
        $list = $this->createList(['keep@example.com', 'NEW@example.com', 'owner@test.example', '', 'new@example.com']);

        $plan = $this->createSync($groups)->plan($list);

        $this->assertSame(['new@example.com'], $plan['add']);
        $this->assertSame(['old@example.com'], $plan['remove']);
        $this->assertSame(1, $plan['unchanged']);
        $this->assertSame(['owner@test.example'], $plan['managers']);
    }

    public function testSyncAddsAndRemoves(): void
    {
        $groups = $this->createGroups([
            'GET groups/list@test.example' => [200, []],
            'GET groups/list@test.example/members' => [200, ['members' => [
                ['email' => 'old@example.com', 'role' => 'MEMBER'],
            ]]],
            'POST groups/list@test.example/members' => [200, []],
            'DELETE groups/list@test.example/members/old@example.com' => [204, []],
        ]);

        $result = $this->createSync($groups)->sync($this->createList(['new@example.com']));

        $this->assertSame(['new@example.com'], $result['added']);
        $this->assertSame(['old@example.com'], $result['removed']);
        $this->assertSame([], $result['failed']);

        $posts = $this->apiRequests('POST');
        $this->assertCount(1, $posts);
        $this->assertSame(['email' => 'new@example.com', 'role' => 'MEMBER'], json_decode($posts[0]['body'], true));
    }

    public function testSyncFailsWhenGroupDoesNotExist(): void
    {
        $sync = $this->createSync($this->createGroups([]));

        $this->expectException(GoogleGroupsException::class);
        $this->expectExceptionMessage('There is no Google group with the address list@test.example');
        $sync->sync($this->createList(['a@example.com']));
    }

    public function testSyncRefusesAddressOutsideAllowedDomains(): void
    {
        $sync = $this->createSync($this->createGroups([], 'test.example'));

        $this->expectException(GoogleGroupsException::class);
        $sync->plan($this->createList([], 'board@svcover.nl'));
    }

    public function testPushAddsSubscribedAddress(): void
    {
        $groups = $this->createGroups([
            'POST groups/list@test.example/members' => [409, ['error' => ['message' => 'Member already exists.']]],
        ]);
        $sync = $this->createSync($groups);

        $sync->pushEmail($this->createList(['a@example.com']), 'A@example.com');

        $this->assertCount(1, $this->apiRequests('POST'));
        $this->assertSame([], $sync->takeErrors(), 'An address that is already a member is not an error');
    }

    public function testPushRemovesUnsubscribedAddress(): void
    {
        $groups = $this->createGroups([
            'DELETE groups/list@test.example/members/gone@example.com' => [204, []],
        ]);
        $sync = $this->createSync($groups);

        $sync->pushEmail($this->createList(['other@example.com']), 'gone@example.com');

        $this->assertCount(1, $this->apiRequests('DELETE'));
        $this->assertSame([], $sync->takeErrors());
    }

    public function testPushKeepsErrorsInsteadOfThrowing(): void
    {
        $groups = $this->createGroups([
            'POST groups/list@test.example/members' => [403, ['error' => ['message' => 'Not Authorized to access this resource/api']]],
        ]);
        $sync = $this->createSync($groups);

        $sync->pushEmail($this->createList(['a@example.com']), 'a@example.com');

        $errors = $sync->takeErrors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Not Authorized', $errors[0]);
        $this->assertSame([], $sync->takeErrors());
    }

    public function testPushDoesNothingForUnmanagedLists(): void
    {
        $sync = $this->createSync($this->createGroups([], 'test.example'));

        $sync->pushEmail($this->createList(['a@example.com'], 'board@svcover.nl'), 'a@example.com');

        $this->assertSame([], $this->requests);
    }

    public function testDisabledWithoutCredentials(): void
    {
        $groups = new GoogleGroups(new ArrayAdapter(), new MockHttpClient(), null, null, null);

        $this->assertFalse($groups->isEnabled());
        $this->assertFalse($groups->isManagedAddress('list@test.example'));
    }
}
