<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('leaflow_sync_state', function (Blueprint $table) {
    $table->uuid('dataset')->primary();
    $table->string('state', 16)->default('waiting');
    $table->unsignedBigInteger('total')->default(0);
    $table->unsignedBigInteger('cursor')->default(0);
    $table->unsignedBigInteger('processed')->default(0);
    $table->unsignedBigInteger('withdrawn')->default(0);
    $table->boolean('replay')->default(false);
    $table->bigInteger('heartbeat')->default(0);
    $table->bigInteger('completed')->default(0);
    $table->bigInteger('audited')->default(0);
    $table->integer('error')->default(0);
});
