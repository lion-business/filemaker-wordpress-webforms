<?php

namespace FileMakerForms\Forms;

use JsonException;
use RuntimeException;

defined('ABSPATH') || exit;

class FileMakerSubmissionResult
{
    public function assertAccepted(array $response): void 
    {
        $scriptResult = $response['response']['scriptResult'] ?? null;

        if (!is_string($scriptResult) || trim($scriptResult) === '') {
            throw new RuntimeException('The FileMaker validation script returned no result.');
        }

        try {
            $result = json_decode($scriptResult, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('The FileMaker validation script returned invalid JSON.', 0, $e);
        }

        if (!is_array($result) || !array_key_exists('success', $result) || !is_bool($result['success'])) {
            throw new RuntimeException('The FileMaker validation script returned an invalid result.');
        }

        if ($result['success'] === true) {
            return;
        }

        $code = $this->safeText($result['code'] ?? null, 'REJECTED', 100);
        $message = $this->safeText($result['message'] ?? null, 'FileMaker rejected the submission.', 500);

        throw new FileMakerRejectedException($code, $message);
    }

    private function safeText(mixed $value, string $fallback, int $maxLength): string 
    {
        if (!is_scalar($value)) {
            return $fallback;
        }

        $value = trim((string) $value);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        if (!is_string($value)) {
            return $fallback;
        }

        $value = trim($value);

        if ($value === '') {
            return $fallback;
        }

        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }
}