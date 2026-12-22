<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use RuntimeException;

defined('ABSPATH') || exit;

final class LocalInboxSettings
{
    public const OPTION = 'filemaker_forms_inbox_retention_days';

    public function days(): ?int
    {
        $value = get_option(self::OPTION, null);

        if ($value === null || $value === false) {
            return null;
        }

        if (!in_array($value, [0, 30, 90, 365, '0', '30', '90', '365'], true)) {
            throw new RuntimeException('INBOX_RETENTION_SETTING_INVALID');
        }

        return (int) $value;
    }

    public function save(int $days): void
    {
        $policy = new LocalInboxPolicy($days);

        update_option(self::OPTION, $policy->days, false);

        if ($this->days() !== $policy->days) {
            throw new RuntimeException('INBOX_RETENTION_SAVE_UNCONFIRMED');
        }
    }
}