<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Flarum\User\UserRepository;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class PreferenceController implements RequestHandlerInterface
{
    public function __construct(private Options $options, private ConnectionInterface $db, private UserRepository $users) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->feed()) return new EmptyResponse(404);
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertCan('viewForum');
        $headers = ['Cache-Control' => 'private, no-store'];
        $id = $request->getQueryParams()['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id)) return new EmptyResponse(400);

        $author = str_starts_with($request->getAttribute('routeName'), 'leaflow.author');
        if ($author) {
            if ((int) $id === (int) $actor->id) return new EmptyResponse(400);
            $this->users->findOrFail($id, $actor);
            $dimension = 'authors';
            $label = 'u:'.$id;
        } else {
            $tag = Taxonomy::visible($actor)->find($id);
            if (!$tag || ($label = Taxonomy::label($tag)) === '') {
                return new JsonResponse(['available' => false], 200, $headers);
            }
            $dimension = Taxonomy::isTopic($tag) ? 'topics' : 'tags';
        }

        $owner = ['dataset' => $this->options->dataset(), 'user_id' => $actor->id];
        $mine = $this->db->table('leaflow_preferences')->where($owner);
        $rows = (clone $mine)->where('target', $id)->whereIn('dimension', $author ? ['authors'] : ['topics', 'tags'])
            ->get()->keyBy('action');
        $state = ['following' => (bool) ($rows['following']->enabled ?? false), 'muted' => (bool) ($rows['muted']->enabled ?? false)];
        if ($request->getMethod() === 'POST') {
            $body = (array) $request->getParsedBody();
            $action = array_key_exists('muted', $body) ? 'muted' : 'following';
            $value = $body[$action] ?? null;
            if (!is_bool($value)) return new EmptyResponse(400);
            if ($state[$action] !== $value) {
                $limit = $author ? ($action === 'muted' ? 500 : null) : 100;
                if ($value && $limit && $mine->where(compact('action', 'dimension'))->where('enabled', true)->count() >= $limit) {
                    return new JsonResponse(['problem' => 'limit'], 422, $headers);
                }
                // Keep the last synchronized name until a rename has reached Leaflow.
                $this->db->table('leaflow_preferences')->upsert([$owner + [
                    'action' => $action, 'dimension' => $rows[$action]->dimension ?? $dimension, 'target' => (int) $id,
                    'label' => $label, 'enabled' => $value, 'event' => bin2hex(random_bytes(16)),
                    'attempts' => 0, 'available' => time(),
                ]], ['dataset', 'user_id', 'action', 'dimension', 'target'], ['enabled', 'event', 'attempts', 'available']);
                $state[$action] = $value;
            }
        }
        if (!$author) $state += ['available' => true, 'dimension' => $dimension];
        return new JsonResponse($state, 200, $headers);
    }
}
