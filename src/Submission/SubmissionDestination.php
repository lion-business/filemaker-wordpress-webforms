<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

defined('ABSPATH') || exit;

interface SubmissionDestination
{
    public function deliver(string $envelope, string $destinationId, int $destinationRevision): SubmissionOutcome;
}