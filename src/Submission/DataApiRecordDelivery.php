<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiSession;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Contracts\CanonicalStructureValidator;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Result array{
 *     status: string,
 *     code: string,
 *     record_id: string
 * }
 */
final class DataApiRecordDelivery
{
    public function __construct(private readonly ConnectionStore $connections, private readonly DataApiTransport $transport) 
    {}

    /** @return Result */
    public function send(int $siteId, DataApiFormTarget $target, int $connectionRevision, string $envelope): array 
    {
        $mutationStarted = false;

        try {
            $target->assertForConnector('data_api');
            $submission = (new CanonicalStructureValidator())->validate($envelope, 'submission');
            $fields = new stdClass();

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

                $fields->{$destination} = $value;
            }

            $body = ['fieldData' => $fields, 'dateformats' => 2];

            if ($target->mode === 'layout_script') {
                $body['script'] = $target->script;
                $body['script.param'] = $target->scriptPayload === 'all_fields' ? $envelope : $target->scriptParameter;
            }

            $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (strlen($json) > DataApiTransport::MAX_REQUEST_BYTES) {
                throw new RuntimeException('TARGET_PAYLOAD_TOO_LARGE');
            }

            $session = new DataApiSession($this->connections, $this->transport, $siteId, $target->connectionId, $connectionRevision, $target->database);

            return $session->run(function(DataApiSession $api) use($target, $json, &$mutationStarted): array {
                // Authentication failure is a confirmed pre-mutation failure.
                $api->authenticate();

                // Once a mutation may have started, never automatically retry.
                $mutationStarted = true;

                $reply = $api->requestOnce('POST', '/layouts/'.rawurlencode($target->layout).'/records', $json);

                if ($reply['status'] < 200 || $reply['status'] >= 300) {
                    return $this->result('outcome_unknown', 'REMOTE_RESPONSE_UNCONFIRMED');
                }

                $document = json_decode($reply['body'], false, 64, JSON_THROW_ON_ERROR);

                if (!$document instanceof stdClass) {
                    return $this->result('outcome_unknown', 'REMOTE_RESPONSE_INVALID');
                }

                $response = $document->response ?? null;
                $messages = $document->messages ?? null;
                $message = is_array($messages) ? ($messages[0] ?? null) : null;
                $recordId = $response instanceof stdClass ? ($response->recordId ?? null) : null;
                $confirmedRecord = is_string($recordId) && preg_match('/^[0-9]{1,64}$/D', $recordId) === 1;

                if (!$message instanceof stdClass || !is_string($message->code ?? null)) {
                    return $this->result($confirmedRecord ? 'script_issue' : 'outcome_unknown', 'REMOTE_RESPONSE_INVALID', $confirmedRecord ? $recordId : '');
                }

                if ($confirmedRecord) {
                    if ($message->code !== '0' || ($target->mode === 'layout_script' && ($response->scriptError ?? null) !== '0')) {
                        return $this->result('script_issue', 'RECORD_CREATED_SCRIPT_UNCONFIRMED', $recordId);
                    }

                    return $this->result('delivered', 'DELIVERY_CONFIRMED', $recordId);
                }

                if ($message->code !== '0') {
                    return $this->result('rejected', 'FILEMAKER_REJECTED');
                }

                return $this->result('outcome_unknown', 'REMOTE_RECORD_UNCONFIRMED');
            });
        } catch (Throwable) {
            return $this->result($mutationStarted ? 'outcome_unknown' : 'not_sent', $mutationStarted ? 'REMOTE_OUTCOME_UNKNOWN' : 'DELIVERY_NOT_STARTED');
        }
    }

    /** @return Result */
    private function result(string $status, string $code, string $recordId = ''): array
    {
        return ['status' => $status, 'code' => $code, 'record_id' => $recordId];
    }
}