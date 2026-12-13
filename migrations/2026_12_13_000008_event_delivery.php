<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('leaflow_events', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->uuid('dataset');
            $t->string('viewer', 70);
            $t->string('kind', 12);
            $t->unsignedBigInteger('item')->nullable();
            $t->unsignedBigInteger('post')->nullable();
            $t->text('payload');
            $t->integer('attempts')->default(0);
            $t->bigInteger('available');
            $t->bigInteger('created');
            $t->index(['dataset', 'kind', 'available']);
            $t->index(['dataset', 'viewer']);
        });
        $schema->create('leaflow_mutes', function (Blueprint $t) {
            $t->uuid('dataset');
            $t->unsignedBigInteger('user_id');
            $t->string('dimension', 8);
            $t->unsignedBigInteger('target');
            $t->string('label', 128);
            $t->boolean('enabled');
            $t->string('event', 32);
            $t->integer('attempts')->default(0);
            $t->bigInteger('available')->nullable();
            $t->primary(['dataset', 'user_id', 'dimension', 'target']);
            $t->index(['dataset', 'available']);
        });
        $schema->create('leaflow_labels', function (Blueprint $t) {
            $t->unsignedBigInteger('post_id')->primary();
            $t->uuid('account');
            $t->uuid('assessment');
            $t->text('checks');
            $t->string('digest', 64);
            $t->string('expected', 12)->nullable();
            $t->string('event', 32)->nullable();
            $t->integer('attempts')->default(0);
            $t->bigInteger('available')->nullable();
            $t->bigInteger('created');
            $t->index('available');
        });
        foreach (['leaflow_reactions','leaflow_follows'] as $name) {
            $schema->table($name, fn (Blueprint $t) => $t->text('attribution')->nullable());
        }
    },
    'down' => function (Builder $schema) {
        foreach (['leaflow_reactions','leaflow_follows'] as $name) {
            $schema->table($name, fn (Blueprint $t) => $t->dropColumn('attribution'));
        }
        foreach (['leaflow_labels','leaflow_events','leaflow_mutes'] as $name) $schema->dropIfExists($name);
    },
];
