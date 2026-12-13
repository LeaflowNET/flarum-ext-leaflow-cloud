<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

$preferences = function (Blueprint $t, bool $legacy = false) {
    $t->uuid('dataset');
    $t->unsignedBigInteger('user_id');
    if (!$legacy) $t->string('action', 12);
    $t->string('dimension', 8);
    $t->unsignedBigInteger('target');
    $t->string('label', 128);
    $t->boolean('enabled');
    $t->string('event', 32);
    $t->integer('attempts')->default(0);
    $t->bigInteger('available')->nullable();
    $t->primary($legacy ? ['dataset', 'user_id', 'dimension', 'target'] : ['dataset', 'user_id', 'action', 'dimension', 'target']);
    $t->index(['dataset', 'available']);
    if (!$legacy) $t->index(['dimension', 'target']);
};

return [
    'up' => function (Builder $schema) use ($preferences) {
        $db = $schema->getConnection();
        if (!$schema->hasTable('leaflow_preferences')) {
            $schema->create('leaflow_preferences', fn (Blueprint $t) => $preferences($t));
        }
        if (!$schema->hasColumn('leaflow_events', 'state_key')) {
            $schema->table('leaflow_events', fn (Blueprint $t) => $t->string('state_key', 96)->nullable()->unique());
        }

        $legacy = ['leaflow_mutes', 'leaflow_interests', 'leaflow_follows', 'leaflow_reactions'];
        foreach ($legacy as $table) {
            if (!$schema->hasTable($table)) continue;
            $query = $db->table($table)->orderBy('dataset')->orderBy('user_id');
            $keys = match ($table) {
                'leaflow_mutes' => ['dimension', 'target'],
                'leaflow_interests' => ['tag_id'],
                'leaflow_follows' => ['kind', 'target'],
                'leaflow_reactions' => ['discussion_id'],
            };
            foreach ($keys as $key) $query->orderBy($key);
            $query->chunk(100, function ($rows) use ($db, $table) {
                $choices = $events = [];
                foreach ($rows as $row) {
                    $target = $row->discussion_id ?? $row->tag_id ?? $row->target;
                    if ($table === 'leaflow_reactions' || ($table === 'leaflow_follows' && $row->kind !== 'author')) {
                        $kind = $row->kind ?? 'like';
                        $viewer = 'u:'.$row->user_id;
                        $body = [
                            'id' => $row->event, 'user_id' => $viewer, 'item_id' => (string) $target,
                            'type' => $row->type ?? (($row->enabled ? '' : 'un').$kind), 'revision' => (int) $row->revision,
                        ];
                        if ($row->attribution) $body['attribution_token'] = $row->attribution;
                        $events[] = [
                            'dataset' => $row->dataset, 'id' => $row->event, 'kind' => 'feedback', 'viewer' => $viewer,
                            'item' => $target, 'state_key' => "$row->dataset/$viewer/$kind/$target",
                            'payload' => json_encode($body, JSON_THROW_ON_ERROR), 'attempts' => $row->attempts,
                            'available' => $row->available ?? time(), 'created' => time(),
                        ];
                        continue;
                    }
                    $choices[] = [
                        'dataset' => $row->dataset, 'user_id' => $row->user_id, 'target' => $target,
                        'action' => $table === 'leaflow_mutes' ? 'muted' : 'following',
                        'dimension' => $row->dimension ?? 'authors', 'label' => $row->label ?? 'u:'.$target,
                        'enabled' => $row->enabled, 'event' => $row->event, 'attempts' => $row->attempts, 'available' => $row->available,
                    ];
                }
                if ($choices) $db->table('leaflow_preferences')->upsert($choices, ['dataset', 'user_id', 'action', 'dimension', 'target']);
                if ($events) $db->table('leaflow_events')->upsert($events, ['state_key']);
            });
        }
        foreach ($legacy as $table) $schema->dropIfExists($table);
    },
    'down' => function (Builder $schema) use ($preferences) {
        $db = $schema->getConnection();
        foreach (['000004_create_leaflow_reactions', '000005_create_leaflow_follows', '000007_create_leaflow_interests'] as $migration) {
            (require __DIR__.'/2026_12_13_'.$migration.'.php')['up']($schema);
        }
        foreach (['leaflow_reactions', 'leaflow_follows'] as $name) {
            $schema->table($name, fn (Blueprint $t) => $t->text('attribution')->nullable());
        }
        $schema->create('leaflow_mutes', fn (Blueprint $t) => $preferences($t, true));
        foreach ($db->table('leaflow_preferences')->orderBy('dataset')->orderBy('user_id')->orderBy('action')->orderBy('dimension')->orderBy('target')->lazy(100) as $row) {
            $values = (array) $row;
            unset($values['action']);
            if ($row->action === 'muted') {
                $db->table('leaflow_mutes')->insert($values);
            } elseif ($row->dimension === 'authors') {
                unset($values['dimension'], $values['label']);
                $db->table('leaflow_follows')->insert($values + ['kind' => 'author', 'revision' => (int) (microtime(true) * 1000000)]);
            } else {
                unset($values['target']);
                $db->table('leaflow_interests')->insert($values + ['tag_id' => $row->target]);
            }
        }
        foreach ($db->table('leaflow_events')->whereNotNull('state_key')->lazyById(100) as $row) {
            $body = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $values = [
                'dataset' => $row->dataset, 'user_id' => substr($row->viewer, 2), 'revision' => $body['revision'],
                'event' => $row->id, 'available' => $row->available, 'attempts' => $row->attempts,
                'attribution' => $body['attribution_token'] ?? null,
            ];
            if (in_array($body['type'], ['like', 'unlike'], true)) {
                $db->table('leaflow_reactions')->insert($values + ['type' => $body['type'], 'discussion_id' => $row->item]);
            } else {
                $enabled = !str_starts_with($body['type'], 'un');
                $db->table('leaflow_follows')->insert($values + [
                    'kind' => $enabled ? $body['type'] : substr($body['type'], 2), 'enabled' => $enabled, 'target' => $row->item,
                ]);
            }
        }
        $db->table('leaflow_events')->whereNotNull('state_key')->delete();
        $schema->table('leaflow_events', fn (Blueprint $t) => $t->dropUnique(['state_key']));
        $schema->table('leaflow_events', fn (Blueprint $t) => $t->dropColumn('state_key'));
        $schema->drop('leaflow_preferences');
    },
];
