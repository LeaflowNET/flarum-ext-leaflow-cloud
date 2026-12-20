<?php

namespace Leaflow\Cloud;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class Preferences
{
    public function __construct(private Options $options, private ConnectionInterface $db, private Cloud $cloud, private LoggerInterface $log) {}

    public function filter(Builder $query, int $user): void
    {
        $blocked = $this->db->table('leaflow_preferences')->select('target')->where([
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'action' => 'muted', 'enabled' => true,
        ]);
        $authors = (clone $blocked)->where('dimension', 'authors');
        $tags = $blocked->whereIn('dimension', ['topics', 'tags']);
        $query->where(fn ($q) => $q->whereNull('discussions.user_id')->orWhereNotIn('discussions.user_id', $authors))
            ->whereNotIn('discussions.id', fn ($q) => $q->select('discussion_id')->from('discussion_tag')->whereIn('tag_id', $tags));
    }

    public function send(string $dataset): void
    {
        $pending = $this->db->table('leaflow_preferences')->where('dataset', $dataset)->where('available', '<=', time());
        $users = (clone $pending)->groupBy('user_id')->orderByRaw('min(available)')->limit(25)->pluck('user_id');
        foreach ($users as $user) {
            $rows = (clone $pending)->where('user_id', $user)->get();
            $actor = User::find($user);
            if (!$actor || $rows->isEmpty()) continue;
            $tagIds = $rows->where('dimension', '!=', 'authors')->pluck('target');
            $tags = Taxonomy::visible($actor)->whereIn('id', $tagIds)->get()->keyBy('id');
            $changes = $updates = [];
            foreach ($rows as $i => $row) {
                $next = null;
                if ($row->enabled) {
                    if ($row->dimension === 'authors') {
                        $next = ['dimension' => 'authors', 'label' => 'u:'.$row->target];
                    } elseif (($tag = $tags->get($row->target)) && ($label = Taxonomy::label($tag)) !== '') {
                        $next = ['dimension' => Taxonomy::isTopic($tag) ? 'topics' : 'tags', 'label' => $label];
                    }
                }
                if (!$next || $next['dimension'] !== $row->dimension || $next['label'] !== $row->label) {
                    $changes[$row->action]['remove'][$row->dimension][] = $row->label;
                }
                if ($next) $changes[$row->action]['add'][$next['dimension']][] = $next['label'];
                $updates[$i] = $next;
            }

            $failed = false;
            try {
                $this->apply($dataset, $user, $changes['following'] ?? [], $changes['muted'] ?? []);
            } catch (\Throwable $e) {
                $this->log->warning('Leaflow preference sync will retry', ['status' => (int) $e->getCode()]);
                $failed = true;
            }
            foreach ($rows as $i => $row) {
                $record = (clone $pending)->where('user_id', $user)->where('action', $row->action)
                    ->where('dimension', $row->dimension)->where('target', $row->target)->where('event', $row->event);
                if ($failed) {
                    $record->update(['attempts' => $row->attempts + 1, 'available' => time() + 30 * (2 ** min(6, $row->attempts))]);
                } elseif ($updates[$i]) {
                    $record->update($updates[$i] + ['available' => null, 'attempts' => 0]);
                } else {
                    $record->delete();
                }
            }
        }
    }

    private function apply(string $dataset, int $user, array $following, array $muted): void
    {
        $path = 'users/'.rawurlencode('u:'.$user).'/';
        $patch = [];
        $preferences = [];
        foreach (['add', 'remove'] as $operation) {
            foreach ($following[$operation] ?? [] as $dimension => $labels) {
                $patch[$operation][$dimension === 'authors' ? 'author_ids' : $dimension] = array_values(array_unique($labels));
                if ($dimension !== 'authors') $preferences['preferred_'.$dimension][$operation] = $labels;
            }
            foreach ($muted[$operation] ?? [] as $dimension => $labels) {
                $preferences['blocked_'.$dimension][$operation] = $labels;
            }
        }
        if ($preferences) {
            // PUT replaces the whole profile, including preferences set outside Flarum.
            $source = $this->cloud->recommendation($dataset, 'GET', $path.'preferences');
            $prefs = [];
            foreach (['preferred_topics', 'preferred_tags', 'blocked_topics', 'blocked_tags', 'blocked_authors', 'preferred_languages'] as $key) {
                if ($key === 'preferred_languages' && !array_key_exists($key, $source)) continue;
                $values = $source[$key] ?? ($key === 'blocked_authors' ? [] : null);
                if (!is_array($values) || !array_is_list($values)) throw new RuntimeException('Incomplete preferences');
                $prefs[$key] = array_values(array_unique(array_merge(
                    array_diff($values, $preferences[$key]['remove'] ?? []), $preferences[$key]['add'] ?? []
                )));
            }
            $this->cloud->recommendation($dataset, 'PUT', $path.'preferences', $prefs);
        }
        if ($patch) $this->cloud->recommendation($dataset, 'PATCH', $path.'following', $patch);
    }
}
