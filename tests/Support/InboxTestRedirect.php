<?php

declare(strict_types=1);

final class InboxTestRedirect extends RuntimeException
{
    public function __construct(public readonly string $url)
    {
        parent::__construct('TEST_INBOX_REDIRECT', 303);
    }
}