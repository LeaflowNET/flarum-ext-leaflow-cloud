<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AccountController implements RequestHandlerInterface
{
    public function __construct(
        private Credentials $credentials,
        private Tokens $tokens,
        private Options $options,
        private Reviews $reviews,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();
        $source = $this->credentials->source();
        $current = $this->current();
        $enabled = $this->options->feed() || $this->options->moderation();

        try {
            switch ($request->getAttribute('routeName')) {
                case 'leaflow.account.save':
                    $json = $request->getParsedBody()['credentials'] ?? null;
                    if (!is_string($json) || strlen($json) > 16384) {
                        return $this->problem('invalid');
                    }
                    try {
                        $account = ServiceAccount::parse($json);
                    } catch (\Throwable) {
                        return $this->problem('invalid');
                    }
                    if (!$account->project) {
                        return $this->problem('invalid');
                    }
                    if ($enabled && ($source === 'demo' || $account->project !== $current?->project)) {
                        return $this->problem('disable_first');
                    }

                    $entry = $this->tokens->exchange($account);
                    $this->credentials->save($json);
                    if ($current && $account->cacheKey() !== $current->cacheKey()) {
                        $this->tokens->forget($current);
                    }
                    $this->tokens->remember($account, $entry);
                    break;

                case 'leaflow.account.check':
                    if (!$current || $source === 'demo') {
                        return $this->problem('invalid');
                    }
                    $this->tokens->get($current, force: true);
                    break;

                case 'leaflow.account.remove':
                    if ($enabled) {
                        return $this->problem('disable_first');
                    }
                    if ($source === 'saved') {
                        $this->credentials->remove();
                        if ($current) {
                            $this->tokens->forget($current);
                        }
                    }
                    break;
            }
        } catch (AuthenticationFailed $e) {
            return $this->problem($e->reason);
        } catch (\Throwable) {
            return $this->problem('storage', 500);
        }

        return new JsonResponse($this->status() + ['reviews' => $this->reviews->summary()], 200, ['Cache-Control' => 'no-store']);
    }

    private function current(): ?ServiceAccount
    {
        try {
            return $this->credentials->load();
        } catch (\Throwable) {
            return null;
        }
    }

    private function status(): array
    {
        $source = $this->credentials->source();
        if ($source === 'demo' || $source === 'missing') {
            return ['source' => $source, 'state' => $source];
        }
        $account = $this->current();
        if (!$account) {
            return ['source' => $source, 'state' => 'invalid'];
        }

        return [
            'source' => $source,
            'project' => $account->project,
            'account' => $account->id,
        ] + $this->tokens->status($account);
    }

    private function problem(string $reason, int $status = 422): JsonResponse
    {
        return new JsonResponse(['problem' => $reason, 'status' => $this->status()], $status, ['Cache-Control' => 'no-store']);
    }
}
