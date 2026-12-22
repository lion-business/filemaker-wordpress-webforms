<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

final class SubmissionDeliveryCoordinator
{
    public function __construct(private SubmissionAdmissionStore $store, private SubmissionDestination $destination, private SubmissionReceiptToken $receipts, private readonly string $secret) {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private delivery binding secret is required.');
        }
    }

    /**
     * Call only after WordPressSubmissionAccess::authorize succeeds.
     * Definitions, placement keys and destinations are server-owned.
     *
     * @param array<array-key, mixed> $deployedKeys
     */
    public function submit(CanonicalFormRecord $form, SubmissionContext $placement, ParsedSubmission $request, array $deployedKeys, string $visitorScope, string $directPeer, string $destinationId,
        int $destinationRevision, string $locale, int $now): string 
    {
        (new SubmissionAuthorization(new SubmissionContextToken($this->secret)))->assertCurrent($form, $placement);

        $expected = new SubmissionContext($placement->siteId, $form, $placement->placementId, $placement->pageId, $placement->placementRevision, $deployedKeys);

        if ($expected->claims() !== $placement->claims()) {
            throw new ContractViolation('PLACEMENT_INVALID');
        }

        if ($now < 1 || $now > 253402300799 || preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1) {
            throw new InvalidArgumentException('Invalid trusted submission locale or clock.');
        }

        $definition = json_decode($form->definitionJson, false, 64, JSON_THROW_ON_ERROR);

        if (!$definition instanceof stdClass || ($definition->key ?? null) !== $form->key || ($definition->revision ?? null) !== $form->revision) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        $values = (new CanonicalSubmittedValues())->validate($definition, $request, $deployedKeys);
        $envelope = json_encode((object) [
            'kind' => 'fm_forms.submission',
            'schema_version' => 1,
            'request_id' => $request->requestId,
            'form' => (object) [
                'id' => $form->id,
                'key' => $form->key,
                'revision' => $form->revision
            ],
            'locale' => $locale,
            'submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'values' => $values
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        (new CanonicalStructureValidator())->validate($envelope, 'submission');

        $attempt = new SubmissionAttempt($placement, $request->requestId, $visitorScope, $values, $destinationId, $destinationRevision, $this->secret);
        $reserved = $this->store->admit($attempt, $directPeer, $now);

        if ($reserved->created) {
            if ($reserved->ownerToken === null) {
                throw new RuntimeException('SUBMISSION_OWNER_MISSING');
            }

            if ($this->store->claim($placement->siteId, $request->requestId, $reserved->ownerToken, $now)) {
                try {
                    $outcome = $this->destination->deliver($envelope, $reserved->destinationId, $reserved->destinationRevision);
                } catch (Throwable) {
                    $outcome = SubmissionOutcome::fromEvidence('unconfirmed');
                }

                if (!$this->store->finishOutcome($placement->siteId, $request->requestId, $reserved->ownerToken, $outcome)) {
                    throw new RuntimeException('SUBMISSION_OUTCOME_UNCONFIRMED');
                }
            }
        }

        return $this->receipts->issue($placement->siteId, $request->requestId, $visitorScope, $now);
    }

    /** @return array{request_id: string, status: string} */
    public function receipt(string $token, int $siteId, string $visitorScope, int $now): array 
    {
        $requestId = $this->receipts->verify($token, $siteId, $visitorScope, $now);

        return ['request_id' => $requestId, 'status' => $this->store->receiptState($siteId, $requestId, $now)];
    }
}