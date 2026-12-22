<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class SubmissionOutcome
{
    private function __construct(public readonly string $state, public readonly string $code, public readonly string $confirmation) 
    {}

    public static function fromEvidence(string $evidence): self
    {
        return match ($evidence) {
            'local_storage' => new self('accepted', 'STORED', 'local_storage'),
            'remote_write' => new self('accepted', 'WRITE_CONFIRMED', 'remote_write'),
            'business_acceptance' => new self('accepted', 'ACCEPTED', 'business_acceptance'),
            'business_rejection' => new self('rejected', 'REJECTED', 'business_rejection'),
            'not_delivered' => new self('error', 'DELIVERY_UNAVAILABLE', 'none'),
            'unconfirmed' => new self('unknown', 'DELIVERY_UNCONFIRMED', 'none'),
            default => throw new InvalidArgumentException('Unsupported delivery evidence.')
        };
    }

    public function contract(string $requestId): stdClass
    {
        if (!CanonicalFormRecord::isUuid($requestId)) {
            throw new InvalidArgumentException('Invalid result request identity.');
        }

        return (object) [
            'kind' => 'fm_forms.result',
            'schema_version' => 1,
            'request_id' => $requestId,
            'status' => $this->state,
            'code' => $this->code,
            'confirmation' => $this->confirmation
        ];
    }
}