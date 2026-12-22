<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class LocalInboxPolicy
{
    public const DEDUPLICATION_SECONDS = 2592000;
    public const MAX_CLOCK = 253370678399;
    public readonly int $days;

    // Null means unconfigured; zero explicitly means manual deletion only.
    public function __construct(?int $days)
    {
        if ($days === null) {
            throw new ContractViolation('INBOX_RETENTION_REQUIRED');
        }

        if (!in_array($days, [0, 30, 90, 365], true)) {
            throw new InvalidArgumentException('Unsupported local inbox retention choice.');
        }

        $this->days = $days;
    }

    public static function assertClock(int $now): void
    {
        if ($now < 1 || $now > self::MAX_CLOCK) {
            throw new InvalidArgumentException('Invalid trusted inbox clock.');
        }
    }

    public function expiresAt(int $now): int
    {
        self::assertClock($now);

        return $this->days === 0 ? 0 : $now + $this->days * 86400;
    }
}