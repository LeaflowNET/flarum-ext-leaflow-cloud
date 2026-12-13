<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

$items = Migration::createTable('leaflow_items', function (Blueprint $table) {
    $table->uuid('dataset');
    $table->unsignedBigInteger('discussion_id');
    $table->bigInteger('revision');
    $table->string('digest', 64);
    $table->boolean('synced');
    // Keep the row after deletion so the next reconciliation can withdraw the item.
    $table->primary(['dataset', 'discussion_id']);
});

// The final migration rollback runs on purge, including for disabled extensions.
return [
    'up' => $items['up'],
    'down' => function (Illuminate\Database\Schema\Builder $schema) use ($items) {
        $credentials = resolve(Leaflow\Cloud\Credentials::class);
        if ($credentials->source() === 'saved') {
            try {
                $account = $credentials->load();
            } catch (RuntimeException|JsonException|TypeError) {
                $account = null;
            }
            if ($account) {
                resolve(Leaflow\Cloud\Tokens::class)->forget($account);
            }
            $credentials->remove();
        }
        $schema->getConnection()->table('settings')->where('key', 'like', 'leaflow-cloud.%')->delete();
        $items['down']($schema);
    },
];
