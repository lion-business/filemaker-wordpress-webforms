<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

defined('ABSPATH') || exit;

final class SubmissionReservation
{
    public function __construct(public bool $created, public string $state, public ?string $ownerToken, public string $destinationId, public int $destinationRevision) 
    {}
}