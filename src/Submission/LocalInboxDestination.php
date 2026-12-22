<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class LocalInboxDestination implements SubmissionDestination
{
    /**
     * Construct from the authorized, server-resolved deployment.
     *
     * @param list<string> $deployedKeys
     * @param Closure(): int $clock
     */
    public function __construct(
        private LocalInboxStore $store,
        private CanonicalFormRecord $form,
        private SubmissionContext $context,
        private array $deployedKeys,
        private LocalInboxPolicy $policy,
        private string $destinationId,
        private int $destinationRevision,
        private string $secret,
        private Closure $clock
    ) {
        if (!CanonicalFormRecord::isUuid($destinationId) || $destinationRevision < 1 || $destinationRevision > 9007199254740991 || strlen($secret) < 32) {
            throw new InvalidArgumentException('Invalid trusted local inbox destination.');
        }
    }

    public function deliver(string $envelope, string $destinationId, int $destinationRevision): SubmissionOutcome 
    {
        if ($destinationId !== $this->destinationId || $destinationRevision !== $this->destinationRevision) {
            throw new ContractViolation('INBOX_DESTINATION_MISMATCH');
        }

        $entry = LocalInboxEntry::fromSubmission($this->form, $this->context, $this->deployedKeys, $envelope, $destinationId, $destinationRevision, $this->policy, ($this->clock)(), $this->secret);

        $this->store->save($entry);

        return SubmissionOutcome::fromEvidence('local_storage');
    }
}