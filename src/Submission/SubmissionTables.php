<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SubmissionTables
{
    public string $limits;
    public string $requests;

    public function __construct(public string $prefix)
    {
        if (preg_match('/^[A-Za-z0-9_]{1,36}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('Unsupported submission table prefix.');
        }

        $this->limits = $prefix.'fm_form_limits';
        $this->requests = $prefix.'fm_form_requests';
    }
}