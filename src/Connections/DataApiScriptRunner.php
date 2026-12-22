<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/** @phpstan-import-type Response from DataApiTransport */
final class DataApiScriptRunner
{
    public function fetch(DataApiSession $session, string $layout, string $script, ?string $parameter = null): string 
    {
        $layout = $this->segment($layout);
        $script = $this->segment($script);

        if ($parameter !== null && (strlen($parameter) > DataApiTransport::MAX_SCRIPT_PARAMETER_BYTES || preg_match('//u', $parameter) !== 1 || str_contains($parameter, "\0"))) {
            throw new InvalidArgumentException('SCRIPT_IMPORT_PARAMETER_INVALID');
        }

        $query = $parameter === null ? [] : ['script.param' => $parameter];

        return $session->run(fn(DataApiSession $api): string => $this->extract($api->requestOnce('GET', "/layouts/$layout/script/$script", '', $query)));
    }

    /** @param Response $reply */
    public function extract(array $reply): string
    {
        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new RuntimeException('SCRIPT_IMPORT_REQUEST_FAILED');
        }

        try {
            $document = (new StrictJsonDecoder())->decode($reply['body'], StrictJsonDecoder::MAX_BYTES, StrictJsonDecoder::MAX_BYTES);
        } catch (Throwable) {
            throw new RuntimeException('SCRIPT_IMPORT_RESPONSE_INVALID');
        }

        if (!$document instanceof stdClass) {
            throw new RuntimeException('SCRIPT_IMPORT_RESPONSE_INVALID');
        }

        $response = $document->response ?? null;
        $messages = $document->messages ?? null;
        $message = is_array($messages) ? ($messages[0] ?? null) : null;

        if (!$response instanceof stdClass || !is_array($messages) || count($messages) !== 1 || !$message instanceof stdClass || !is_string($message->code ?? null)) {
            throw new RuntimeException('SCRIPT_IMPORT_RESPONSE_INVALID');
        }

        if ($message->code !== '0') {
            throw new RuntimeException('SCRIPT_IMPORT_REQUEST_FAILED');
        }

        if (!is_string($response->scriptError ?? null)) {
            throw new RuntimeException('SCRIPT_IMPORT_RESPONSE_INVALID');
        }

        if ($response->scriptError !== '0') {
            throw new RuntimeException('SCRIPT_IMPORT_SCRIPT_FAILED');
        }

        $result = $response->scriptResult ?? null;

        if (!is_string($result) || trim($result) === '') {
            throw new RuntimeException('SCRIPT_IMPORT_RESULT_INVALID');
        }

        (new StrictJsonDecoder())->decode($result);

        return $result;
    }

    private function segment(string $value): string
    {
        if (trim($value) === '' || strlen($value) > 255 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0 || str_contains($value, '/') || str_contains($value, '\\')
            || in_array($value, ['.', '..'], true)) {
            throw new InvalidArgumentException('SCRIPT_IMPORT_CONFIGURATION_INVALID');
        }

        return rawurlencode($value);
    }
}