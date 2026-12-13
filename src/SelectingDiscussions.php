<?php

namespace Leaflow\Cloud;

use Illuminate\Database\Eloquent\Builder;

final readonly class SelectingDiscussions
{
    public function __construct(public Builder $query) {}
}
