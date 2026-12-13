<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\UserState;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Likes\Event\PostWasUnliked;
use Illuminate\Database\ConnectionInterface;

final class Reactions
{
    public function __construct(private Options $options, private ConnectionInterface $db, private EventDelivery $events, private RequestContext $context) {}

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
        $this->queue($user, $id, 'like', $event instanceof PostWasLiked);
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
                $this->queue($state->user_id, $state->discussion_id, $kind, $after);
            }
        }
    }

    private function queue(int $user, string $item, string $kind, bool $enabled): void
    {
        $this->events->state($user, $item, $kind, $enabled, $this->context->token($user, (int) $item));
    }
}
