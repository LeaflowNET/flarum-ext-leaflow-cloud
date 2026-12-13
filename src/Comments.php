<?php

namespace Leaflow\Cloud;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Post\Event\Posted;
use Illuminate\Contracts\Cache\Repository;

final class Comments
{
    public function __construct(private Options $options, private RequestContext $context,
        private EventDelivery $delivery, private Repository $cache) {}

    public function handle(Posted|PostWasApproved $event): void
    {
        $post = $event->post;
        if (!$this->options->feed() || !$post->user_id || $post->number <= 1 || $post->hidden_at
            || !Catalog::visible()->whereKey($post->discussion_id)->exists()) return;
        $key = 'leaflow.reply.'.$this->options->dataset().'.'.$post->user_id.'.'.$post->discussion_id.'.'.$post->id;
        if ($event instanceof Posted) {
            $token = $this->context->token($post->user_id, $post->discussion_id);
            if (!$post->is_approved) {
                if ($token) $this->cache->put($key, $token, 1800);
                return;
            }
        } else {
            $token = $this->cache->get($key);
        }
        if (!$post->is_approved || $post->is_private) return;
        $body = ['type' => 'comment', 'item_id' => (string) $post->discussion_id];
        if ($token) $body['attribution_token'] = $token;
        $this->delivery->add('u:'.$post->user_id, 'feedback', 'comment:'.$post->id, $body, $post->id);
    }
}
