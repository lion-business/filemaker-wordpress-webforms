<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class SubmissionAttempt
{
    public string $digest;

    public function __construct(public SubmissionContext $context, public string $requestId, string $visitorScope, stdClass $values, public string $destinationId, public int $destinationRevision, string $secret) {
        if (!CanonicalFormRecord::isUuid($requestId) || !CanonicalFormRecord::isUuid($destinationId) || $destinationRevision < 1 || $destinationRevision > 9007199254740991 || strlen($visitorScope) < 32
            || strlen($visitorScope) > 512 || strlen($secret) < 32) {
            throw new InvalidArgumentException('Invalid trusted submission attempt.');
        }

        $encoded = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (strlen($encoded) > PublicSubmissionParser::MAX_BYTES) {
            throw new InvalidArgumentException('Canonical submission values exceed the admission bound.');
        }

        $key = hash_hmac('sha256', 'filemaker-forms:request-binding:v1', $secret, true);

        $this->digest = hash_hmac('sha256', json_encode([$context->claims(), $requestId, $visitorScope, $values], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $key);
    }
}