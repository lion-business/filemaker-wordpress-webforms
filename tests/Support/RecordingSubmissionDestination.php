<?php
declare(strict_types=1);

use FileMakerForms\Submission\SubmissionDestination;
use FileMakerForms\Submission\SubmissionOutcome;

final class RecordingSubmissionDestination implements SubmissionDestination
{
    public array $calls = [];
    public ?Closure $behavior = null;

    public function deliver(string $envelope, string $destinationId, int $destinationRevision): SubmissionOutcome 
    {
        $this->calls[] = [$envelope, $destinationId, $destinationRevision];

        return $this->behavior === null ? SubmissionOutcome::fromEvidence('remote_write') : ($this->behavior)($envelope, $destinationId, $destinationRevision);
    }
}