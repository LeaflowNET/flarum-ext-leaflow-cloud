<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Leaflow\Cloud\Credentials;

return [
    'up' => function (Builder $schema) {
        $schema->table('leaflow_reviews', fn (Blueprint $table) => $table->uuid('project')->nullable());
        $rows = $schema->getConnection()->table('leaflow_reviews');
        if ($rows->exists() && ($project = resolve(Credentials::class)->projectKey())) {
            $rows->whereNull('project')->update(['project' => $project]);
        }
    },
    'down' => fn (Builder $schema) => $schema->table('leaflow_reviews', fn (Blueprint $table) => $table->dropColumn('project')),
];
