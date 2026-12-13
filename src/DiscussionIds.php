<?php

namespace Leaflow\Cloud;

use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;

final class DiscussionIds implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'leaflowIds';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $state->getQuery()->whereIn('discussions.id', array_slice($this->asIntArray($value), 0, 50), 'and', $negate);
    }
}
