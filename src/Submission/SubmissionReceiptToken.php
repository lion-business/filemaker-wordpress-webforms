<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class SubmissionReceiptToken
{
    public const LIFETIME = 900;
    private readonly string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private receipt secret is required.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:result-receipt:v1', $secret, true);
    }

    public function issue(int $siteId, string $requestId, string $visitorScope, int $now): string 
    {
        $this->trusted($siteId, $visitorScope, $now);

        if (!CanonicalFormRecord::isUuid($requestId)) {
            throw new InvalidArgumentException('Invalid receipt request identity.');
        }

        $payload = json_encode([
            'site' => $siteId,
            'request' => $requestId,
            'audience' => $this->audience($visitorScope),
            'issued' => $now,
            'expires' => $now + self::LIFETIME
        ], JSON_THROW_ON_ERROR);

        $message = 'p1.'.$this->encode($payload);

        return $message.'.'.hash_hmac('sha256', $message, $this->key);
    }

    public function verify(string $token, int $siteId, string $visitorScope, int $now): string 
    {
        $this->trusted($siteId, $visitorScope, $now);

        if (strlen($token) > 2048 || preg_match('/^p1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $token, $parts) !== 1) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        if (!hash_equals(hash_hmac('sha256', 'p1.'.$parts[1], $this->key), $parts[2])) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);

        if ($raw === false || $this->encode($raw) !== $parts[1]) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        try {
            $d = (new StrictJsonDecoder())->decode($raw, 2048);
        } catch (ContractViolation) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        if (!$d instanceof stdClass || count(get_object_vars($d)) !== 5 || ($d->site ?? null) !== $siteId || !is_string($d->request ?? null) || !CanonicalFormRecord::isUuid($d->request)
            || !is_string($d->audience ?? null) || !is_int($d->issued ?? null) || !is_int($d->expires ?? null)) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        if (!hash_equals($this->audience($visitorScope), $d->audience) || $d->issued < 1 || $d->issued > $now || $d->expires - $d->issued !== self::LIFETIME || $now >= $d->expires) {
            throw new ContractViolation('SUBMISSION_RECEIPT_INVALID');
        }

        return $d->request;
    }

    private function trusted(int $siteId, string $scope, int $now): void
    {
        if ($siteId < 1 || strlen($scope) < 32 || strlen($scope) > 512 || $now < 1 || $now > 9007199254740091) {
            throw new InvalidArgumentException('Invalid trusted receipt context.');
        }
    }

    private function audience(string $scope): string
    {
        return hash_hmac('sha256', "visitor\0".$scope, $this->key);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}