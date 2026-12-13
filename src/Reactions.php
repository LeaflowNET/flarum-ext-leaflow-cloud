<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\UserState;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Likes\Event\PostWasUnliked;
use Illuminate\Database\ConnectionInterface;

final class Reactions
{
    public function __construct(private Options $options, private ConnectionInterface $db, private Cloud $cloud, private RequestContext $context) {}

    public function handle(PostWasLiked|PostWasUnliked $event): void
    {
        $post = $event->post;
        if (!$this->options->feed() || !$post->is_approved || $post->hidden_at || $post->is_private
            || !Catalog::visible($event->user)->whereKey($post->discussion_id)->exists()) {
            return;
        }
        $user = (int) $event->user->id;
        $id = (string) $post->discussion_id;
        if ($event instanceof PostWasUnliked && $this->db->table('post_likes')
            ->join('posts', 'posts.id', '=', 'post_likes.post_id')->where('posts.discussion_id', $id)
            ->whereNull('posts.hidden_at')->where('posts.is_private', false)->where('posts.is_approved', true)
            ->where('post_likes.user_id', $event->user->id)->exists()) {
            return;
        }
        $this->db->table('leaflow_reactions')->upsert([[
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'discussion_id' => $id,
            'revision' => (int) (microtime(true) * 1000000), 'event' => bin2hex(random_bytes(16)),
            'attribution' => $this->context->token($user, (int) $id),
            'type' => $event instanceof PostWasLiked ? 'like' : 'unlike', 'attempts' => 0, 'available' => time(),
        ]], ['dataset', 'user_id', 'discussion_id']);
    }

    // Read-position updates also save UserState. Only a subscription change is relevant.
    public function subscription(UserState $state): void
    {
        if (!$state->isDirty('subscription') || !$this->options->feed()
            || !Catalog::visible()->whereKey($state->discussion_id)->exists()) {
            return;
        }
        foreach (['follow' => 'bookmark', 'ignore' => 'hide'] as $value => $kind) {
            $before = $state->getRawOriginal('subscription') === $value;
            $after = $state->subscription === $value;
            if ($before !== $after) {
                $this->follow($state->user_id, $kind, $state->discussion_id, $after);
            }
        }
    }

    public function followsAuthor(int $user, int $author): bool
    {
        return (bool) $this->db->table('leaflow_follows')->where([
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'kind' => 'author', 'target' => $author,
        ])->value('enabled');
    }

    public function follow(int $user, string $kind, int $target, bool $enabled): void
    {
        $this->db->table('leaflow_follows')->upsert([[
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'kind' => $kind, 'target' => $target,
            'attribution' => $kind === 'author' ? null : $this->context->token($user, $target),
            'enabled' => $enabled, 'revision' => (int) (microtime(true) * 1000000),
            'event' => bin2hex(random_bytes(16)), 'attempts' => 0, 'available' => time(),
        ]], ['dataset', 'user_id', 'kind', 'target']);
    }

    // Claim by event so a late response cannot clear a newer choice.
    public function send(?int $user = null, ?string $id = null): void
    {
        if (!$this->options->feed()) {
            return;
        }
        $dataset = $this->options->dataset();
        $events = $claims = [];
        $tables = $user === null ? ['leaflow_reactions', 'leaflow_follows'] : ['leaflow_reactions'];
        foreach ($tables as $table) {
            $query = $this->db->table($table)->where('dataset', $dataset)->where('available', '<=', time());
            if ($user !== null) {
                $query->where('user_id', $user)->where('discussion_id', $id);
            }
            foreach ($query->orderBy('available')->limit(50)->get() as $row) {
                $record = fn () => $this->db->table($table)->where('dataset', $dataset)
                    ->where('user_id', $row->user_id)->where('event', $row->event);
                if (!$record()->where('available', '<=', time())->update(['available' => time() + 90])) {
                    continue;
                }
                if (($row->kind ?? null) === 'author') {
                    try {
                        $this->cloud->recommendation($dataset, 'PATCH', 'users/'.rawurlencode('u:'.$row->user_id).'/following', [
                            ($row->enabled ? 'add' : 'remove') => ['author_ids' => ['u:'.$row->target]],
                        ]);
                        if ($row->enabled) {
                            $record()->update(['available' => null, 'attempts' => 0]);
                        } else {
                            $record()->delete();
                        }
                    } catch (\Throwable) {
                        $this->retry($row, $record);
                        break;
                    }
                    continue;
                }
                $target = $row->discussion_id ?? $row->target;
                if (!Catalog::visible()->whereKey($target)->exists()) {
                    $record()->delete();
                    continue;
                }
                $events[] = [
                    'user_id' => 'u:'.$row->user_id, 'item_id' => (string) $target,
                    'id' => $row->event, 'type' => $row->type ?? (($row->enabled ? '' : 'un').$row->kind),
                    'revision' => (int) $row->revision,
                ] + ($row->attribution ? ['attribution_token' => $row->attribution] : []);
                $claims[] = [$row, $record];
            }
        }
        if (!$events) {
            return;
        }
        try {
            $this->cloud->recommendation($dataset, 'POST', 'feedback:batchRecord', ['events' => $events]);
        } catch (\Throwable) {
            foreach ($claims as [$row, $record]) {
                $this->retry($row, $record);
            }
            return;
        }
        foreach ($claims as [, $record]) {
            $record()->delete();
        }
    }

    private function retry(object $row, callable $record): void
    {
        $attempts = min(7, $row->attempts + 1);
        $record()->update(['available' => time() + 30 * (2 ** ($attempts - 1)), 'attempts' => $attempts]);
    }
}
