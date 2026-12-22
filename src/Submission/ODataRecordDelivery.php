<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\StrictJsonDecoder;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Result from DataApiRecordDelivery
 * @phpstan-import-type Response from DataApiTransport
 */
final class ODataRecordDelivery
{
    public function __construct(private readonly ConnectionStore $connections, private readonly ?ODataClient $client = null) 
    {}

    /** @return Result */
    public function send(int $siteId, DataApiFormTarget $target, int $connectionRevision, string $envelope): array {

        $started = false;

        try {
            $target->assertForConnector('odata');
            $submission = (new CanonicalStructureValidator())->validate($envelope, 'submission');
            $connection = $this->connections->runtime($siteId, $target->connectionId, $connectionRevision, 'odata');
            $client = $this->client ?? new ODataClient(new DataApiTransport(protocol: 'odata'));

            $onTransmit = static function() use(&$started): void {
                $started = true;
            };

            if ($target->mode === 'odata_script') {
                $receipt = $client->script($target->connectionId, $connection['base_url'], $connection['username'], $connection['password'], $target->database, $target->script, $envelope, onTransmit: $onTransmit);

                return (new ScriptDeliveryReceipt())->parse($receipt, $submission->request_id);
            }

            $fields = [];

            foreach ($target->mapping as $key => $destination) {
                if (!property_exists($submission->values, $key)) {
                    continue;
                }

                $value = $submission->values->{$key};

                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (!is_string($item)) {
                            throw new RuntimeException('TARGET_VALUE_INVALID');
                        }
                    }

                    $value = implode("\r", $value);
                }

                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    throw new RuntimeException('TARGET_VALUE_INVALID');
                }

                $fields[$destination] = $value;
            }

            $reply = $client->create($target->connectionId, $connection['base_url'], $connection['username'], $connection['password'], $target->database, $target->layout, $fields, onTransmit: $onTransmit);

            return $this->tableReply($reply);

        } catch (Throwable) {
            return ['status' => $started ? 'outcome_unknown' : 'not_sent', 'code' => $started ? 'REMOTE_OUTCOME_UNKNOWN' : 'DELIVERY_NOT_STARTED', 'record_id' => ''];
        }
    }

    /**
     * @param Response $reply
     * @return Result
     */
    private function tableReply(array $reply): array
    {
        $document = (new StrictJsonDecoder())->decode($reply['body']);

        if (!$document instanceof stdClass) {
            throw new RuntimeException('ODATA_RESPONSE_INVALID');
        }

        $recordId = $document->ROWID ?? null;
        $confirmedId = (is_string($recordId) || is_int($recordId)) && preg_match('/^[0-9]{1,64}$/D', (string) $recordId) === 1;

        if (!property_exists($document, 'error') && ($reply['status'] === 201 || ($reply['status'] === 200 && $confirmedId))) {
            return ['status' => 'delivered', 'code' => 'DELIVERY_CONFIRMED', 'record_id' => $confirmedId ? (string) $recordId : ''];
        }

        $error = $document->error ?? null;
        $errorCode = $error instanceof stdClass ? ($error->code ?? null) : null;

        if ($reply['status'] >= 400 && $reply['status'] < 500 && !in_array($reply['status'], [408, 429], true) && ((is_string($errorCode) && $errorCode !== '') || is_int($errorCode))) {
            return ['status' => 'rejected', 'code' => 'FILEMAKER_REJECTED', 'record_id' => ''];
        }

        return ['status' => 'outcome_unknown', 'code' => 'REMOTE_RESPONSE_UNCONFIRMED', 'record_id' => ''];
    }
}