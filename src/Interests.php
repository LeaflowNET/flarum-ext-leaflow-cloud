<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class Interests implements RequestHandlerInterface
{
    public function __construct(
        private Options $options, private Mutes $mutes, private ConnectionInterface $db, private Cloud $cloud, private LoggerInterface $log,
    ) {}

    private function entries(string $dataset): Builder
    {
        return $this->db->table('leaflow_interests')->where('dataset', $dataset);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->feed()) {
            return new EmptyResponse(404);
        }
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertCan('viewForum');
        $headers = ['Cache-Control' => 'private, no-store'];
        $id = $request->getQueryParams()['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            return new EmptyResponse(400);
        }
        $tag = Taxonomy::visible($actor)->find($id);
        if (!$tag || ($label = Taxonomy::label($tag)) === '') {
            return new JsonResponse(['available' => false], 200, $headers);
        }
        $dataset = $this->options->dataset();
        $dimension = Taxonomy::isTopic($tag) ? 'topics' : 'tags';
        $mine = $this->entries($dataset)->where('user_id', $actor->id);
        $current = (clone $mine)->where('tag_id', $id)->first();
        $enabled = (bool) ($current->enabled ?? false);
        $body = (array) $request->getParsedBody();
        $change = $request->getMethod() === 'POST' && array_key_exists('muted', $body) ? $body : null;
        $muted = $this->mutes->state($actor->id, $dimension, $tag->id, $label, $change);
        if ($request->getMethod() === 'POST' && !$change) {
            $value = $request->getParsedBody()['following'] ?? null;
            if (!is_bool($value)) {
                return new EmptyResponse(400);
            }
            if ($value && !$enabled && $mine->where('enabled', true)->where('dimension', $dimension)->count() >= 100) {
                return new JsonResponse(['problem' => 'limit'], 422, $headers);
            }
            if ($value !== $enabled) {
                $this->db->table('leaflow_interests')->upsert([[
                    'dataset' => $dataset, 'user_id' => $actor->id, 'tag_id' => $tag->id,
                    'dimension' => $dimension, 'label' => $label, 'enabled' => $value,
                    'event' => bin2hex(random_bytes(16)), 'attempts' => 0, 'available' => time(),
                ]], ['dataset', 'user_id', 'tag_id'], ['enabled', 'event', 'attempts', 'available']);
                $enabled = $value;
            }
        }
        return new JsonResponse(['available' => true, 'dimension' => $dimension, 'following' => $enabled, 'muted' => $muted], 200, $headers);
    }

    // Run under the catalog's per-dataset lease. Coalesce all changes for the same viewer.
    public function send(string $dataset): void
    {
        $blocked = $this->db->table('leaflow_mutes')->where('dataset', $dataset);
        $users = $this->entries($dataset)->where('available', '<=', time())->distinct()->limit(25)->pluck('user_id')
            ->merge((clone $blocked)->where('available', '<=', time())->distinct()->limit(25)->pluck('user_id'))->unique();
        foreach ($users as $userId) {
            $rows = $this->entries($dataset)->where('user_id', $userId)->where('available', '<=', time())->get();
            $mutes = (clone $blocked)->where('user_id', $userId)->where('available', '<=', time())->get();
            if ($rows->isEmpty() && $mutes->isEmpty()) continue;
            $mute = fn ($row) => (clone $blocked)->where('user_id', $userId)->where('dimension', $row->dimension)
                ->where('target', $row->target)->where('event', $row->event);
            $record = fn ($row) => $this->entries($dataset)->where('user_id', $userId)->where('tag_id', $row->tag_id)->where('event', $row->event);
            $actor = User::find($userId);
            $tags = $actor ? Taxonomy::visible($actor)->whereIn('id', $rows->pluck('tag_id')->merge($mutes->pluck('target')))->get()->keyBy('id') : collect();
            $patch = $updated = [];
            foreach ($rows as $row) {
                $tag = $tags->get($row->tag_id);
                $new = null;
                if ($row->enabled && $tag && ($label = Taxonomy::label($tag)) !== '') {
                    $new = ['dimension' => Taxonomy::isTopic($tag) ? 'topics' : 'tags', 'label' => $label];
                    $patch['add'][$new['dimension']][] = $label;
                }
                if (!$new || $new['dimension'] !== $row->dimension || $new['label'] !== $row->label) {
                    $patch['remove'][$row->dimension][] = $row->label;
                }
                $updated[$row->tag_id] = $new;
            }
            $changes = $newLabels = [];
            foreach ($mutes as $m) {
                $label = null;
                if ($m->enabled && $actor) {
                    if ($m->dimension === 'authors') {
                        $label = $m->label;
                    } elseif (($tag = $tags->get($m->target)) && (Taxonomy::isTopic($tag) ? 'topics' : 'tags') === $m->dimension) {
                        $label = Taxonomy::label($tag);
                    }
                }
                if ($label) $changes['add'][$m->dimension][] = $label;
                if ($label !== $m->label) $changes['remove'][$m->dimension][] = $m->label;
                $newLabels[$m->dimension][$m->target] = $label;
            }
            try {
                $this->apply($dataset, $userId, $patch, $changes);
                foreach ($mutes as $m) {
                    if ($label = $newLabels[$m->dimension][$m->target]) {
                        $mute($m)->update(['label' => $label, 'available' => null, 'attempts' => 0]);
                    } else {
                        $mute($m)->delete();
                    }
                }
                foreach ($rows as $row) {
                    if ($new = $updated[$row->tag_id]) {
                        $record($row)->update($new + ['available' => null, 'attempts' => 0]);
                    } else {
                        $record($row)->delete();
                    }
                }
            } catch (\Throwable $e) {
                $this->log->warning('Leaflow preference sync will retry', ['status' => (int) $e->getCode()]);
                foreach ($mutes as $m) {
                    $mute($m)->update(['attempts' => $m->attempts + 1, 'available' => time() + 30 * (2 ** min(6, $m->attempts))]);
                }
                foreach ($rows as $row) {
                    $record($row)->update(['attempts' => $row->attempts + 1,
                        'available' => time() + 30 * (2 ** min(6, $row->attempts))]);
                }
            }
        }
    }

    private function apply(string $dataset, int $user, array $patch, array $changes): void
    {
        $path = 'users/'.rawurlencode('u:'.$user).'/';
        // PUT replaces the complete document, including muted authors. Never replace on a failed read.
        $source = $this->cloud->recommendation($dataset, 'GET', $path.'preferences');
        $prefs = [];
        foreach (['preferred_topics', 'preferred_tags', 'blocked_topics', 'blocked_tags', 'blocked_authors'] as $key) {
            $values = $source[$key] ?? ($key === 'blocked_authors' ? [] : null);
            if (!is_array($values) || !array_is_list($values)) {
                throw new RuntimeException('Incomplete preferences');
            }
            $prefs[$key] = $values;
        }
        foreach (['authors', 'topics', 'tags'] as $field) {
            $key = 'blocked_'.$field;
            $prefs[$key] = array_values(array_unique(array_merge(
                array_diff($prefs[$key], $changes['remove'][$field] ?? []), $changes['add'][$field] ?? []
            )));
        }
        $following = [];
        foreach (['topics', 'tags'] as $field) {
            $add = array_unique($patch['add'][$field] ?? []);
            $remove = array_diff(array_unique($patch['remove'][$field] ?? []), $add);
            $key = 'preferred_'.$field;
            $prefs[$key] = array_values(array_unique(array_merge(array_diff($prefs[$key], $remove), $add)));
            if ($add) {
                $following['add'][$field] = array_values($add);
            }
            if ($remove) {
                $following['remove'][$field] = array_values($remove);
            }
        }
        $this->cloud->recommendation($dataset, 'PUT', $path.'preferences', $prefs);
        if ($following) $this->cloud->recommendation($dataset, 'PATCH', $path.'following', $following);
    }
}
