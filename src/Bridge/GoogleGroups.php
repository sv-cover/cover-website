<?php

namespace App\Bridge;

use App\Exception\GoogleGroupsException;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Minimal client for the Google Workspace Admin SDK Directory API, limited to
 * reading groups and managing their members.
 *
 * Authenticates with a service account that has domain-wide delegation, acting
 * as a Workspace admin user. See docs/google_groups.md.
 */
class GoogleGroups
{
    private const API_URL = 'https://admin.googleapis.com/admin/directory/v1/';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const SCOPES = [
        'https://www.googleapis.com/auth/admin.directory.group.readonly',
        'https://www.googleapis.com/auth/admin.directory.group.member',
    ];

    // How many requests to have in flight at once when changing many members
    private const CONCURRENCY = 8;

    private HttpClientInterface $client;
    private string $credentialsPath;
    private string $adminUser;
    private ?array $credentials = null;
    private array $domains;

    public function __construct(
        private CacheInterface $cache,
        HttpClientInterface $baseClient,
        ?string $credentialsPath,
        ?string $adminUser,
        ?string $domains = null,
    ) {
        $this->credentialsPath = (string) $credentialsPath;
        $this->adminUser = (string) $adminUser;
        $this->client = new RetryableHttpClient($baseClient, maxRetries: 3);
        $this->domains = array_values(array_filter(array_map(
            fn($domain) => strtolower(trim($domain)),
            explode(',', (string) $domains)
        )));
    }

    /**
     * Whether the website is configured to talk to Google at all.
     */
    public function isEnabled(): bool
    {
        return $this->credentialsPath !== '' && $this->adminUser !== '';
    }

    /**
     * Whether the website may touch the group with this address. When
     * GOOGLE_GROUPS_DOMAINS is set, only groups in those domains are managed.
     */
    public function isManagedAddress(?string $address): bool
    {
        if (!$this->isEnabled() || empty($address) || !str_contains($address, '@'))
            return false;

        if (empty($this->domains))
            return true;

        $domain = strtolower(substr($address, strrpos($address, '@') + 1));
        return in_array($domain, $this->domains, true);
    }

    public function getDomains(): array
    {
        return $this->domains;
    }

    public function groupExists(string $groupKey): bool
    {
        $response = $this->request('GET', 'groups/' . rawurlencode($groupKey));

        if ($response->getStatusCode() === 404)
            return false;

        $this->assertSuccess($response, sprintf('Could not look up group %s', $groupKey));
        return true;
    }

    /**
     * @return array<int, array{email: string, role: string, type: string}>
     */
    public function getMembers(string $groupKey): array
    {
        $members = [];
        $pageToken = null;

        do {
            $query = ['maxResults' => 200];
            if ($pageToken)
                $query['pageToken'] = $pageToken;

            $response = $this->request('GET', 'groups/' . rawurlencode($groupKey) . '/members', ['query' => $query]);
            $this->assertSuccess($response, sprintf('Could not list the members of %s', $groupKey));
            $data = $response->toArray();

            foreach ($data['members'] ?? [] as $member)
                $members[] = [
                    'email' => strtolower($member['email'] ?? ''),
                    'role' => $member['role'] ?? 'MEMBER',
                    'type' => $member['type'] ?? 'USER',
                ];

            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        return $members;
    }

    /**
     * Add one member. Returns false if the address was already a member.
     */
    public function addMember(string $groupKey, string $email): bool
    {
        $result = $this->addMembers($groupKey, [$email]);
        if (isset($result['failed'][$email]))
            throw new GoogleGroupsException($result['failed'][$email]);
        return in_array($email, $result['done'], true);
    }

    /**
     * Remove one member. Returns false if the address was not a member.
     */
    public function removeMember(string $groupKey, string $email): bool
    {
        $result = $this->removeMembers($groupKey, [$email]);
        if (isset($result['failed'][$email]))
            throw new GoogleGroupsException($result['failed'][$email]);
        return in_array($email, $result['done'], true);
    }

    /**
     * @return array{done: string[], skipped: string[], failed: array<string, string>}
     *  skipped: already a member
     */
    public function addMembers(string $groupKey, array $emails): array
    {
        return $this->bulk($emails, fn(string $email) => $this->request(
            'POST',
            'groups/' . rawurlencode($groupKey) . '/members',
            ['json' => ['email' => $email, 'role' => 'MEMBER']],
        ), skipStatus: 409, action: 'add');
    }

    /**
     * @return array{done: string[], skipped: string[], failed: array<string, string>}
     *  skipped: not a member (or no such group)
     */
    public function removeMembers(string $groupKey, array $emails): array
    {
        return $this->bulk($emails, fn(string $email) => $this->request(
            'DELETE',
            'groups/' . rawurlencode($groupKey) . '/members/' . rawurlencode($email),
        ), skipStatus: 404, action: 'remove');
    }

    private function bulk(array $emails, callable $send, int $skipStatus, string $action): array
    {
        $result = ['done' => [], 'skipped' => [], 'failed' => []];

        foreach (array_chunk(array_values($emails), self::CONCURRENCY) as $chunk) {
            // Start all requests in this chunk before reading any of them, so they run concurrently
            $responses = [];
            foreach ($chunk as $email)
                $responses[$email] = $send($email);

            foreach ($responses as $email => $response) {
                try {
                    $status = $response->getStatusCode();
                    if ($status >= 200 && $status < 300)
                        $result['done'][] = $email;
                    elseif ($status === $skipStatus)
                        $result['skipped'][] = $email;
                    else
                        $result['failed'][$email] = $this->errorMessage($response, sprintf('Could not %s %s', $action, $email));
                } catch (\Throwable $e) {
                    $result['failed'][$email] = $e->getMessage();
                }
            }
        }

        return $result;
    }

    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        if (!$this->isEnabled())
            throw new GoogleGroupsException('Google Groups is not configured');

        $options['auth_bearer'] = $this->getAccessToken();

        return $this->client->request($method, self::API_URL . $path, $options);
    }

    private function assertSuccess(ResponseInterface $response, string $context): void
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300)
            throw new GoogleGroupsException($this->errorMessage($response, $context));
    }

    private function errorMessage(ResponseInterface $response, string $context): string
    {
        $data = $response->toArray(false);
        $message = $data['error']['message'] ?? $data['error_description'] ?? $data['error'] ?? 'unknown error';
        if (!is_string($message))
            $message = json_encode($message);
        return sprintf('%s: %s (HTTP %d)', $context, $message, $response->getStatusCode());
    }

    private function getAccessToken(): string
    {
        $key = 'google_groups_token_' . sha1($this->credentialsPath . '|' . $this->adminUser);

        return $this->cache->get($key, function (ItemInterface $item): string {
            $response = $this->client->request('POST', self::TOKEN_URL, [
                'body' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $this->createJwt(),
                ],
            ]);

            if ($response->getStatusCode() !== 200)
                throw new GoogleGroupsException($this->errorMessage($response, 'Could not get a Google access token'));

            $data = $response->toArray();
            // Refresh a few minutes before Google expires it
            $item->expiresAfter(max(60, ($data['expires_in'] ?? 3600) - 300));
            return $data['access_token'];
        });
    }

    private function createJwt(): string
    {
        $credentials = $this->getCredentials();
        $now = time();

        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $credentials['client_email'],
            'sub' => $this->adminUser,
            'scope' => implode(' ', self::SCOPES),
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $input = self::base64url(json_encode($header)) . '.' . self::base64url(json_encode($claims));

        $key = openssl_pkey_get_private($credentials['private_key']);
        if ($key === false || !openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256))
            throw new GoogleGroupsException('Could not sign the Google token request with the service account key');

        return $input . '.' . self::base64url($signature);
    }

    private function getCredentials(): array
    {
        if ($this->credentials === null) {
            if (!is_readable($this->credentialsPath))
                throw new GoogleGroupsException(sprintf('Cannot read Google service account file %s', $this->credentialsPath));

            $data = json_decode(file_get_contents($this->credentialsPath), true);
            if (empty($data['client_email']) || empty($data['private_key']))
                throw new GoogleGroupsException('The Google service account file has no client_email or private_key');

            $this->credentials = $data;
        }
        return $this->credentials;
    }

    private static function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
