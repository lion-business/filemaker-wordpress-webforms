<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;

defined('ABSPATH') || exit;

/** @phpstan-import-type Result from DataApiRecordDelivery */
class ScriptDeliveryReceipt
{
    /** @return Result */
    public function parse(string $json, string $requestId): array
    {
        $document = (new StrictJsonDecoder())->decode($json, 16384);

        if (!$document instanceof stdClass) {
            throw new ContractViolation('SCRIPT_RECEIPT_INVALID');
        }

        foreach (array_keys(get_object_vars($document)) as $key) {
            if (!in_array($key, ['kind', 'schema_version', 'request_id', 'status', 'record_id'], true)) {
                throw new ContractViolation('SCRIPT_RECEIPT_INVALID');
            }
        }

        if (($document->kind ?? null) !== 'fm_forms.delivery_result' || ($document->schema_version ?? null) !== 1 || ($document->request_id ?? null) !== $requestId || !in_array($document->status ?? null, ['accepted', 'rejected'], true)) {
            throw new ContractViolation('SCRIPT_RECEIPT_INVALID');
        }

        $recordId = property_exists($document, 'record_id') ? $document->record_id : '';

        if (!is_string($recordId) || preg_match('/^(?:[0-9]{1,64})?$/D', $recordId) !== 1) {
            throw new ContractViolation('SCRIPT_RECEIPT_INVALID');
        }

        if ($document->status === 'accepted') {
            return ['status' => 'delivered', 'code' => 'DELIVERY_CONFIRMED', 'record_id' => $recordId];
        }

        return ['status' => $recordId === '' ? 'rejected' : 'script_issue', 'code' => $recordId === '' ? 'FILEMAKER_REJECTED' : 'RECORD_CREATED_SCRIPT_UNCONFIRMED', 'record_id' => $recordId];
    }
}