<?php

namespace Leaflow\Cloud;

use Flarum\Tags\Tag;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

final class Taxonomy
{
    public function __construct(private ConnectionInterface $db) {}

    public static function visible(?User $actor = null): Builder
    {
        $public = Tag::query()->whereVisibleTo(new Guest())->where('is_restricted', false)->where('is_hidden', false);
        if ($actor && !$actor->isGuest()) {
            $public->whereVisibleTo($actor);
        }
        $parents = (clone $public)->whereNull('parent_id')->select('id');
        return $public->where(fn ($q) => $q->whereNull('parent_id')->orWhereIn('parent_id', $parents));
    }

    public static function isTopic(Tag $tag): bool
    {
        return $tag->is_primary && $tag->parent_id === null;
    }

    public static function label(Tag $tag): string
    {
        $name = preg_replace('/[\x00\r\n]+/u', ' ', $tag->name);
        return preg_replace('/^\s+|\s+$/u', '', mb_substr($name, 0, self::isTopic($tag) ? 128 : 64));
    }

    public function forDiscussions(array $ids): array
    {
        $links = $this->db->table('discussion_tag')->whereIn('discussion_id', $ids)
            ->get(['discussion_id', 'tag_id']);
        $tags = self::visible()->whereIn('id', $links->pluck('tag_id')->unique())->get()->keyBy('id');
        $map = [];
        foreach ($links->groupBy('discussion_id') as $id => $group) {
            $topics = $labels = [];
            foreach ($group as $link) {
                $tag = $tags->get($link->tag_id);
                if (!$tag || ($name = self::label($tag)) === '') {
                    continue;
                }
                if (self::isTopic($tag)) {
                    $topics[] = $tag;
                } else {
                    $labels[] = $name;
                }
            }
            // The first primary tag in Flarum order supplies the single topic.
            usort($topics, fn ($a, $b) => [$a->position, $a->id] <=> [$b->position, $b->id]);
            if ($topics) {
                $map[$id]['topic'] = self::label(array_shift($topics));
                foreach ($topics as $other) {
                    $labels[] = rtrim(mb_substr(self::label($other), 0, 64));
                }
            }
            if ($labels) {
                sort($labels, SORT_STRING);
                $map[$id]['tags'] = array_slice(array_values(array_unique($labels)), 0, 32);
            }
        }
        return $map;
    }
}
