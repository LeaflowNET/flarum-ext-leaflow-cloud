<?php

namespace Leaflow\Cloud;

use Flarum\Foundation\AbstractServiceProvider;

final class CloudProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(RequestContext::class);
    }
}
