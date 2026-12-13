<?php

namespace Leaflow\Cloud;

use GuzzleHttp\Client;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

final class Tokens
{
    public function __construct(private Repository $cache, private Client $http) {}

    public function status(ServiceAccount $account): array
    {
        $key = $account->cacheKey();
        $entry = $this->cache->get($key);
        $expires = $entry['expires'] ?? $this->cache->get($key.'.expiry');
        $error = $entry['error'] ?? null;
        $valid = isset($entry['token']) && $expires > time();

        return [
            'state' => match (true) {
                $error !== null => $valid ? 'stale' : 'failed',
                $valid => time() >= $entry['refresh'] ? 'expiring' : 'ready',
                $expires !== null && $expires <= time() => 'expired',
                default => 'idle',
            },
            'expires' => $valid ? $expires : null,
            'error' => $error,
        ];
    }

    public function forget(ServiceAccount $account): void
    {
        $this->cache->forget($account->cacheKey());
        $this->cache->forget($account->cacheKey().'.expiry');
    }

    public function get(ServiceAccount $account, #[\SensitiveParameter] ?string $rejected = null, bool $force = false): string
    {
        $key = $account->cacheKey();
        $cached = $this->cache->get($key);
        if (!$force && $rejected === null && isset($cached['token']) && $cached['refresh'] > time()) {
            return $cached['token'];
        }

        // Re-read after taking the lock. Concurrent 401s must not evict a newer token.
        $refresh = function () use ($key, $account, $rejected, $force) {
            $entry = $this->cache->get($key);
            if ($rejected !== null && ($entry['token'] ?? null) === $rejected) {
                $this->forget($account);
                $entry = null;
            }
            $valid = isset($entry['token']) && $entry['expires'] > time();
            if (!$force && $valid && $entry['refresh'] > time()) {
                return $entry['token'];
            }
            if (!$force && ($entry['retry'] ?? 0) > time()) {
                if ($valid) {
                    return $entry['token'];
                }
                throw new AuthenticationFailed($entry['error']);
            }

            try {
                $fresh = $this->exchange($account);
                $this->remember($account, $fresh);
                return $fresh['token'];
            } catch (AuthenticationFailed $e) {
                // Only transient failures may use the remaining lifetime of a valid token.
                $fallback = $valid && $entry['expires'] > time() && in_array($e->reason, ['unavailable', 'limited'], true);
                $failure = ['error' => $e->reason, 'retry' => time() + 15];
                $this->cache->put($key, $failure + ($fallback ? $entry : []), $fallback ? $entry['expires'] - time() : 60);
                if ($fallback && !$force) {
                    return $entry['token'];
                }
                throw $e;
            }
        };

        return $this->locked($key, $refresh);
    }

    public function reject(ServiceAccount $account, #[\SensitiveParameter] string $token): void
    {
        $key = $account->cacheKey();
        $this->locked($key, function () use ($key, $token) {
            if (($this->cache->get($key)['token'] ?? null) === $token) {
                $this->cache->put($key, ['error' => 'unauthorized', 'retry' => time() + 15], 60);
            }
        });
    }

    private function locked(string $key, callable $callback): mixed
    {
        $store = $this->cache->getStore();

        return $store instanceof LockProvider
            ? $store->lock($key.'.lock', 12)->block(9, $callback)
            : $callback();
    }

    public function remember(ServiceAccount $account, #[\SensitiveParameter] array $entry): void
    {
        $ttl = $entry['expires'] - time();
        $key = $account->cacheKey();
        $this->cache->put($key, $entry, $ttl);
        // Keep only the timestamp after expiry so admins can distinguish an expired session.
        $this->cache->put($key.'.expiry', $entry['expires'], $ttl + 86400);
    }

    public function exchange(ServiceAccount $account): array
    {
        $start = time();
        try {
            $response = $this->http->request('POST', ServiceAccount::TOKEN_URI, [
                'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 2, 'timeout' => 8,
                'json' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $account->assertion(),
                ],
            ]);
        } catch (\Throwable) {
            throw new AuthenticationFailed('unavailable');
        }
        $code = $response->getStatusCode();
        if ($code !== 200) {
            throw new AuthenticationFailed(match ($code) {
                400, 401, 403 => 'rejected',
                429 => 'limited',
                default => 'unavailable',
            });
        }
        $result = json_decode((string) $response->getBody(), true, 16);
        $token = $result['access_token'] ?? null;
        $ttl = $result['expires_in'] ?? null;
        $date = $result['expires_at'] ?? null;
        $expires = is_string($date) ? strtotime($date) : false;
        if (!is_string($token) || trim($token) === '' || ($result['token_type'] ?? null) !== 'Bearer'
            || !is_int($ttl) || $ttl <= 0 || !$expires || min($expires, $start + $ttl) <= time()) {
            throw new AuthenticationFailed('bad_response');
        }
        $expires = min($expires, $start + $ttl);
        $refresh = $expires - min(60, max(1, intdiv($expires - $start, 5)));

        return compact('token', 'expires', 'refresh');
    }
}
