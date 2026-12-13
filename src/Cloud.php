<?php

namespace Leaflow\Cloud;

use GuzzleHttp\Client;
use RuntimeException;

final class Cloud
{
    private const JOBS = 'https://moderation.leaflow.cloud/api/v1/jobs';
    private const DATASETS = 'https://recommendation.leaflow.cloud/api/v1/datasets';

    public function __construct(private Credentials $credentials, private Tokens $tokens, private Client $http) {}

    public function submit(string $text, string $revision, array $policy): array
    {
        $receipt = $this->request('POST', self::JOBS, ['content' => ['input' => $text] + ReviewPolicy::checks($policy)],
            ['Idempotency-Key' => $revision], $delay);
        if (!ServiceAccount::isUuid($receipt['id'] ?? null)) {
            throw new RuntimeException('Invalid moderation receipt.');
        }

        return [$receipt['id'], $delay];
    }

    public function poll(string $id, array $policy): array
    {
        if (!ServiceAccount::isUuid($id)) {
            throw new RuntimeException('Invalid moderation job ID.');
        }
        $job = $this->request('GET', self::JOBS.'/'.$id, null, [], $delay);
        if (($job['id'] ?? null) !== $id) {
            throw new RuntimeException('Mismatched moderation job.');
        }
        [$state, $findings] = match ($job['status'] ?? '') {
            'queued', 'running' => ['waiting', []],
            'succeeded' => ReviewPolicy::decide($policy, $job['result'] ?? []),
            default => ['error', []],
        };

        return [$state, $delay, $findings, $job['result']['id'] ?? null];
    }

    public function label(string $assessment, string $type, string $check, string $expected): void
    {
        if (!ServiceAccount::isUuid($assessment) || !in_array($type, ['rules', 'categories'], true)
            || !preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $check)) throw new RuntimeException('Invalid moderation check');
        $url = 'https://moderation.leaflow.cloud/api/v1/moderations/'.$assessment.'/feedback/'.$type.'/'.$check;
        $this->request($expected === 'withdraw' ? 'DELETE' : 'PUT', $url,
            $expected === 'withdraw' ? null : ['expected' => $expected]);
    }

    public function datasets(int $page): array
    {
        return $this->request('GET', self::DATASETS.'?page='.$page.'&page_size=50', null);
    }

    public function createDataset(string $name): array
    {
        return $this->request('POST', self::DATASETS, [
            'name' => $name, 'domain' => 'forum', 'data_improvement_mode' => 'project_private',
        ]);
    }

    public function recommendation(string $dataset, string $method, string $path, ?array $body = null): array
    {
        if (!ServiceAccount::isUuid($dataset)) {
            throw new RuntimeException('Invalid dataset ID.');
        }

        return $this->request($method, self::DATASETS."/$dataset/$path", $body);
    }

    private function request(string $method, string $url, ?array $body, array $headers = [], ?int &$delay = null): array
    {
        $account = $this->credentials->load();
        $token = $this->tokens->get($account);
        $options = ['allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 2, 'timeout' => 8];
        if ($body !== null) {
            $options['json'] = $body;
        }
        for ($attempt = 0; ; $attempt++) {
            $options['headers'] = $headers + ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
            $response = $this->http->request($method, $url, $options);
            $status = $response->getStatusCode();
            if ($status === 401) {
                if ($attempt === 1) {
                    $this->tokens->reject($account, $token);
                    throw new AuthenticationFailed('unauthorized');
                }
                $token = $this->tokens->get($account, $token);
                continue;
            }
            if ($status === 204) {
                return [];
            }
            if (!in_array($status, [200, 201, 202], true)) {
                throw new RuntimeException("Leaflow HTTP $status", $status);
            }
            $delay = max(1, (int) ($response->getHeaderLine('Retry-After') ?: 3));

            return json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        }
    }
}
