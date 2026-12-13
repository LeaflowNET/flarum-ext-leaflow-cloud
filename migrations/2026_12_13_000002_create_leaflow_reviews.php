<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('leaflow_reviews', function (Blueprint $table) {
    $table->string('kind', 12);
    $table->unsignedBigInteger('target_id');
    $table->primary(['kind', 'target_id']);
    $table->string('revision', 32)->unique();
    $table->unsignedBigInteger('actor_id');
    $table->boolean('manual');
    $table->string('digest', 64);
    $table->mediumText('proposal')->nullable();
    $table->uuid('job')->nullable();
    $table->string('state', 16);
    $table->integer('attempts');
    $table->bigInteger('available');
    $table->bigInteger('created');
    $table->index(['state', 'available']);
});
