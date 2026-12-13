<?php

namespace Leaflow\Cloud;

final class AuthenticationFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Leaflow authentication failed: '.$reason);
    }
}
