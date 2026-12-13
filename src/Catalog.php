<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\Discussion;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

final class Catalog
{
    public static function visible(?User $actor = null): Builder
    {
        $query = Discussion::query()
            ->whereVisibleTo(new Guest())
            ->whereNull('discussions.hidden_at')
            ->where('discussions.is_private', false)
            ->where('discussions.is_approved', true)
            ->whereHas('firstPost', fn ($post) => $post->whereNull('posts.hidden_at')->where('posts.is_private', false)
                ->where('posts.is_approved', true));

        if ($actor && !$actor->isGuest()) {
            $query->whereVisibleTo($actor);
        }

        return $query;
    }
}
