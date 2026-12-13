<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('leaflow_reactions', function (Blueprint $table) {
    $table->uuid('dataset');
    $table->unsignedBigInteger('user_id');
    $table->unsignedBigInteger('discussion_id');
    $table->primary(['dataset', 'user_id', 'discussion_id']);
    $table->unsignedBigInteger('revision');
    $table->string('type', 8);
    $table->string('event', 32);
    $table->integer('attempts')->default(0);
    $table->bigInteger('available');
    $table->index(['dataset', 'available']);
});
