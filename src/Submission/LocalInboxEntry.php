<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class LocalInboxEntry
{
    public const MAX_PAYLOAD_BYTES = 1572864;

    private function __construct(public int $siteId, public string $requestId, public string $bindingDigest, public string $payloadJson, public int $receivedAt, public int $expiresAt) 
    {}

    /**
     *
     * @param list<string> $deployedKeys
     */
    public static function fromSubmission(CanonicalFormRecord $form, SubmissionContext $context, array $deployedKeys, string $envelope, string $destinationId, int $destinationRevision, LocalInboxPolicy $policy, int $now, string $secret): self 
    {
        LocalInboxPolicy::assertClock($now);

        if (strlen($secret) < 32 || !CanonicalFormRecord::isUuid($destinationId) || $destinationRevision < 1 || $destinationRevision > 9007199254740991) {
            throw new InvalidArgumentException('Invalid trusted local inbox destination.');
        }

        $definition = (new LocalInboxEligibility())->validate($form);
        $expected = new SubmissionContext($context->siteId, $form, $context->placementId, $context->pageId, $context->placementRevision, $deployedKeys);

        if ($expected->claims() !== $context->claims()) {
            throw new ContractViolation('PLACEMENT_INVALID');
        }

        $document = (new CanonicalStructureValidator())->validate($envelope, 'submission');
        $submittedAt = strtotime($document->submitted_at);

        if (!is_int($submittedAt) || $submittedAt > $now || $document->form->id !== $form->id || $document->form->key !== $form->key || $document->form->revision !== $form->revision) {
            throw new ContractViolation('INBOX_SUBMISSION_CONTEXT_INVALID');
        }

        $values = (new CanonicalSubmittedValues())->validate($definition, new ParsedSubmission('json', $document->request_id, '', '', $document->values), $deployedKeys);

        if (self::encode($values) !== self::encode($document->values)) {
            throw new ContractViolation('INBOX_SUBMISSION_VALUES_INVALID');
        }

        $payload = self::encode((object) [
            'kind' => 'fm_forms.local_entry',
            'schema_version' => 1,
            'context' => (object) $context->claims(),
            'source_id' => $form->sourceId,
            'destination' => (object) ['id' => $destinationId, 'revision' => $destinationRevision],
            'definition' => $definition,
            'submission' => $document
        ]);

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new ContractViolation('INBOX_PAYLOAD_TOO_LARGE');
        }

        $key = hash_hmac('sha256', 'filemaker-forms:local-inbox:v1', $secret, true);

        return new self($context->siteId, $document->request_id, hash_hmac('sha256', $payload, $key), $payload, $now, $policy->expiresAt($now));
    }

    private static function encode(stdClass $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}