<?php

declare(strict_types=1);

final class ConnectionsTestRedirect extends RuntimeException
{
    public function __construct(public readonly string $url)
    {
        parent::__construct('TEST_CONNECTIONS_REDIRECT', 303);
    }
}