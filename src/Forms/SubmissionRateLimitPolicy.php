<?php

namespace FileMakerForms\Forms;

use RuntimeException;

defined('ABSPATH') || exit;

class SubmissionRateLimitPolicy
{
    private const MAX_ATTEMPTS = 10;
    private const WINDOW_SECONDS = 300;

    public function __construct(private string $secret) 
    {
        if ($this->secret === '') {
            throw new RuntimeException('Rate limit secret cannot be empty.');
        }
    }

    public function key(int $formId, string $ip, string $userAgent): string 
    {
        return 'fm_forms_rate_'.hash_hmac('sha256', "$formId|$ip|$userAgent", $this->secret);
    }

    public function assertAllowed(int $attempts): void 
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            throw new RuntimeException('Too many form submissions.');
        }
    }

    public function nextAttempts(int $attempts): int 
    {
        return max(0, $attempts) + 1;
    }

    public function windowSeconds(): int
    {
        return self::WINDOW_SECONDS;
    }

    public function maxAttempts(): int
    {
        return self::MAX_ATTEMPTS;
    }
}