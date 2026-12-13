<?php

namespace Leaflow\Cloud;

use Flarum\Foundation\ValidationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Flarum\Locale\TranslatorInterface;

final class Mutes
{
    public function __construct(private Options $options, private ConnectionInterface $db, private TranslatorInterface $translator) {}

    public function state(int $user, string $dimension, int $target, string $label, ?array $change): bool
    {
        $mine = $this->db->table('leaflow_mutes')->where([
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'dimension' => $dimension,
        ]);
        $old = (bool) (clone $mine)->where('target', $target)->value('enabled');
        if ($change === null) return $old;
        $enabled = $change['muted'];
        if (!is_bool($enabled) || ($enabled && !$old && $mine->where('enabled', true)->count() >= ($dimension === 'authors' ? 500 : 100))) {
            throw new ValidationException(['muted' => $this->translator->trans('leaflow-cloud.forum.mute_limit')]);
        }
        if ($old !== $enabled) {
            $this->db->table('leaflow_mutes')->upsert([[
                'dataset' => $this->options->dataset(), 'user_id' => $user, 'dimension' => $dimension, 'target' => $target,
                'label' => $label, 'enabled' => $enabled, 'event' => bin2hex(random_bytes(16)), 'attempts' => 0, 'available' => time(),
            ]], ['dataset', 'user_id', 'dimension', 'target'], ['enabled', 'event', 'attempts', 'available']);
        }
        return $enabled;
    }

    public function filter(Builder $query, int $user): void
    {
        $blocked = $this->db->table('leaflow_mutes')->select('target')->where([
            'dataset' => $this->options->dataset(), 'user_id' => $user, 'enabled' => true,
        ]);
        $authors = (clone $blocked)->where('dimension', 'authors');
        $tags = $blocked->whereIn('dimension', ['topics', 'tags']);
        $query->where(fn ($q) => $q->whereNull('discussions.user_id')->orWhereNotIn('discussions.user_id', $authors))
            ->whereNotIn('discussions.id', fn ($q) => $q->select('discussion_id')->from('discussion_tag')->whereIn('tag_id', $tags));
    }
}
