<?php

declare(strict_types=1);

final class ManualImportTestRedirect extends RuntimeException
{
    public function __construct(public readonly string $url)
    {
        parent::__construct('TEST_MANUAL_REDIRECT', 303);
    }
}