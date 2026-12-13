<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\Event\Renamed;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Tag;
use Illuminate\Database\ConnectionInterface;

final class CatalogChanged
{
    public function __construct(private ConnectionInterface $db) {}

    public function handle(Renamed|DiscussionWasTagged $event): void
    {
        // A change made while recommendations are disabled must sync on reactivation.
        $this->db->table('leaflow_items')->where('discussion_id', $event->discussion->id)
            ->update(['synced' => false, 'digest' => '']);
    }

    public function tagSaved(Tag $tag): void
    {
        if ($tag->isDirty(['name', 'is_hidden', 'is_restricted', 'is_primary', 'parent_id', 'position'])) {
            $this->invalidateTag($tag);
        }
    }

    public function invalidateTag(Tag $tag): void
    {
        $this->db->table('leaflow_mutes')->whereIn('dimension', ['topics','tags'])
            ->where(fn ($q) => $q->where('target', $tag->id)
                ->orWhereIn('target', fn ($children) => $children->from('tags')->select('id')->where('parent_id', $tag->id)))
            ->update(['available' => time(), 'event' => bin2hex(random_bytes(16))]);
        $this->db->table('leaflow_interests')->where('tag_id', $tag->id)
            ->orWhereIn('tag_id', fn ($children) => $children->from('tags')->select('id')->where('parent_id', $tag->id))
            ->update(['available' => time(), 'event' => bin2hex(random_bytes(16))]);
        $this->db->table('leaflow_items')->whereIn('discussion_id', fn ($query) => $query
            ->from('discussion_tag')->select('discussion_id')->where('tag_id', $tag->id)
            ->orWhereIn('tag_id', fn ($children) => $children->from('tags')->select('id')->where('parent_id', $tag->id)))
            ->update(['synced' => false, 'digest' => '']);
    }
}
