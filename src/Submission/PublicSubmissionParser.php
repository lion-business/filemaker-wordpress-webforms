<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class PublicSubmissionParser
{
    public const MAX_BYTES = 262144;
    private const MAX_PAIRS = 20005;
    private const META = [
        'action',
        'fm_request_id',
        'fm_context',
        '_wpnonce',
        'fm_honeypot'
    ];

    public function read(mixed $stream): string
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException('A readable request stream is required.');
        }

        $body = stream_get_contents($stream, self::MAX_BYTES + 1);

        if ($body === false) {
            throw new ContractViolation('REQUEST_BODY_UNREADABLE');
        }

        if (strlen($body) > self::MAX_BYTES) {
            throw new ContractViolation('REQUEST_TOO_LARGE');
        }

        return $body;
    }

    public function parse(string $body, string $contentType): ParsedSubmission
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new ContractViolation('REQUEST_TOO_LARGE');
        }

        if (strlen($contentType) > 255 || preg_match('/^[ \t]*(application\/json|application\/x-www-form-urlencoded)[ \t]*(?:;[ \t]*charset[ \t]*=[ \t]*(?:utf-8|"utf-8")[ \t]*)?$/iD', $contentType, $match) !== 1) {
            throw new ContractViolation('REQUEST_MEDIA_UNSUPPORTED');
        }

        $encoding = strtolower($match[1]) === 'application/json' ? 'json' : 'html';
        $document = $encoding === 'json' ? (new StrictJsonDecoder())->decode($body, self::MAX_BYTES) : $this->form($body);

        if (!$document instanceof stdClass || array_diff(array_keys(get_object_vars($document)), [...self::META, 'values']) !== [] || !(($document->values ?? null) instanceof stdClass)) {
            throw new ContractViolation('REQUEST_SHAPE_INVALID');
        }

        foreach (self::META as $key) {
            if (!is_string($document->{$key} ?? null)) {
                throw new ContractViolation('REQUEST_METADATA_INVALID');
            }
        }

        if ($document->action !== 'filemaker_form_submit_v2' || !CanonicalFormRecord::isUuid($document->fm_request_id) || !$this->token($document->fm_context, 4096) || !$this->token($document->_wpnonce, 128)) {
            throw new ContractViolation('REQUEST_METADATA_INVALID');
        }

        if ($document->fm_honeypot !== '') {
            throw new ContractViolation('REQUEST_REJECTED');
        }

        if (count(get_object_vars($document->values)) > 200) {
            throw new ContractViolation('REQUEST_FIELD_LIMIT');
        }

        foreach (get_object_vars($document->values) as $key => $value) {
            if (!self::validKey((string) $key)) {
                throw new ContractViolation('REQUEST_FIELD_KEY_INVALID');
            }

            $this->value($value);
        }

        return new ParsedSubmission($encoding, $document->fm_request_id, $document->fm_context, $document->_wpnonce, $document->values);
    }

    public static function validKey(string $key): bool
    {
        return strlen($key) <= 64 && preg_match('/^(?!fm_)(?!wp_)[a-z][a-z0-9_]*$/D', $key) === 1 && !in_array($key, ['action', 'submit', 'reset'], true);
    }

    private function form(string $body): stdClass
    {
        $document = (object) ['values' => new stdClass()];
        $parts = explode('&', $body, self::MAX_PAIRS + 1);

        if (count($parts) > self::MAX_PAIRS) {
            throw new ContractViolation('REQUEST_PAIR_LIMIT');
        }

        foreach ($parts as $part) {
            $pair = explode('=', $part, 2);

            if (count($pair) !== 2) {
                throw new ContractViolation('REQUEST_ENCODING_INVALID');
            }

            $name = $this->decode($pair[0]);
            $value = $this->decode($pair[1]);

            if (in_array($name, self::META, true)) {
                if (property_exists($document, $name)) {
                    throw new ContractViolation('REQUEST_MULTIPLICITY_INVALID');
                }

                $document->{$name} = $value;
                continue;
            }

            if (preg_match('/^values\[([a-z][a-z0-9_]*)\](\[\])?$/D', $name, $field) !== 1 || !self::validKey($field[1])) {
                throw new ContractViolation('REQUEST_FIELD_KEY_INVALID');
            }

            $key = $field[1];
            $array = isset($field[2]);
            $exists = property_exists($document->values, $key);

            if (!$array) {
                if ($exists) {
                    throw new ContractViolation('REQUEST_MULTIPLICITY_INVALID');
                }

                $document->values->{$key} = $value;
            } else {
                $previous = $exists ? $document->values->{$key} : [];

                if (!is_array($previous) || count($previous) >= 100 || in_array($value, $previous, true)) {
                    throw new ContractViolation('REQUEST_MULTIPLICITY_INVALID');
                }

                $previous[] = $value;
                $document->values->{$key} = $previous;
            }
        }

        return $document;
    }

    private function decode(string $value): string
    {
        if (preg_match('/%(?![a-f0-9]{2})/i', $value) === 1) {
            throw new ContractViolation('REQUEST_ENCODING_INVALID');
        }

        $decoded = rawurldecode(str_replace('+', ' ', $value));

        if (strlen($decoded) > 20000 || preg_match('//u', $decoded) !== 1 || str_contains($decoded, "\0")) {
            throw new ContractViolation('REQUEST_TEXT_INVALID');
        }

        return $decoded;
    }

    private function token(string $value, int $limit): bool
    {
        return $value !== '' && strlen($value) <= $limit && preg_match('/[\x00-\x20\x7f]/', $value) === 0;
    }

    private function value(mixed $value): void
    {
        if (is_string($value)) {
            if (strlen($value) > 20000 || preg_match('//u', $value) !== 1 || str_contains($value, "\0")) {
                throw new ContractViolation('REQUEST_TEXT_INVALID');
            }

            return;
        }

        if ($value === null || is_int($value) || (is_float($value) && is_finite($value))) {
            return;
        }

        if (is_array($value) && array_is_list($value) && count($value) <= 100) {
            $seen = [];

            foreach ($value as $item) {
                if (!is_string($item) || strlen($item) > 20000 || preg_match('//u', $item) !== 1 || preg_match_all('/./us', $item) > 255 || str_contains($item, "\0") || isset($seen['value:'.$item])) {
                    throw new ContractViolation('REQUEST_ARRAY_INVALID');
                }

                $seen['value:'.$item] = true;
            }

            return;
        }

        throw new ContractViolation('REQUEST_VALUE_TYPE_INVALID');
    }
}