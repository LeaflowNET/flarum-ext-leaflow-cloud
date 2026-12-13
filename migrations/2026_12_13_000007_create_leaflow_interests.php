<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('leaflow_interests', function (Blueprint $table) {
    $table->uuid('dataset');
    $table->unsignedBigInteger('user_id');
    $table->unsignedBigInteger('tag_id');
    $table->primary(['dataset', 'user_id', 'tag_id']);
    $table->string('dimension', 8);
    $table->string('label', 128);
    $table->boolean('enabled');
    $table->string('event', 32);
    $table->integer('attempts')->default(0);
    $table->bigInteger('available')->nullable();
    $table->index(['dataset', 'available']);
    $table->index('tag_id');
});
