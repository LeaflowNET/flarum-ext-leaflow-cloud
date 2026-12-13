<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('leaflow_follows', function (Blueprint $table) {
    $table->uuid('dataset');
    $table->unsignedBigInteger('user_id');
    $table->string('kind', 12);
    $table->unsignedBigInteger('target');
    $table->primary(['dataset', 'user_id', 'kind', 'target']);
    $table->boolean('enabled');
    $table->unsignedBigInteger('revision');
    $table->string('event', 32);
    $table->integer('attempts')->default(0);
    $table->bigInteger('available')->nullable();
    $table->index(['dataset', 'available']);
});
