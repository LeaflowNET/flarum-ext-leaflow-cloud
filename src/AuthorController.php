<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Flarum\User\UserRepository;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AuthorController implements RequestHandlerInterface
{
    public function __construct(private Options $options, private Mutes $mutes, private Reactions $reactions, private UserRepository $users) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->feed()) {
            return new EmptyResponse(404);
        }
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertCan('viewForum');
        $id = $request->getQueryParams()['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id) || (int) $id === (int) $actor->id) {
            return new EmptyResponse(400);
        }
        $author = $this->users->findOrFail($id, $actor);
        $enabled = $this->reactions->followsAuthor($actor->id, $author->id);
        $body = (array) $request->getParsedBody();
        $change = $request->getMethod() === 'POST' && array_key_exists('muted', $body) ? $body : null;
        $muted = $this->mutes->state($actor->id, 'authors', $author->id, 'u:'.$author->id, $change);
        if ($request->getMethod() === 'POST' && !$change) {
            $value = $request->getParsedBody()['following'] ?? null;
            if (!is_bool($value)) {
                return new EmptyResponse(400);
            }
            if ($value !== $enabled) {
                $this->reactions->follow($actor->id, 'author', $author->id, $value);
                $enabled = $value;
            }
        }
        return new JsonResponse(['following' => $enabled, 'muted' => $muted], 200, ['Cache-Control' => 'private, no-store']);
    }
}
