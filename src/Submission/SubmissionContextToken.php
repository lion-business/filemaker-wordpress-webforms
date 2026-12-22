<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class SubmissionContextToken
{
    public const LIFETIME = 900;
    private readonly string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private signing secret of at least 32 bytes is required.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:render-context:v1', $secret, true);
    }

    public function issue(SubmissionContext $context, string $visitorScope, int $now): string 
    {
        $this->clock($now);

        $payload = json_encode([
            'context' => $context->claims(),
            'audience' => $this->audience($visitorScope),
            'issued' => $now,
            'expires' => $now + self::LIFETIME
        ], JSON_THROW_ON_ERROR);

        $encoded = $this->encode($payload);
        $message = "r1.$encoded";

        return $message.'.'.hash_hmac('sha256', $message, $this->key);
    }

    public function verify(string $token, SubmissionContext $expected, string $visitorScope, int $now): void 
    {
        $this->clock($now);
        $audience = $this->audience($visitorScope);

        if (strlen($token) > 4096 || preg_match('/^r1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $token, $parts) !== 1) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        $message = 'r1.'.$parts[1];

        if (!hash_equals(hash_hmac('sha256', $message, $this->key), $parts[2])) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);

        if ($raw === false || $this->encode($raw) !== $parts[1]) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        try {
            $document = (new StrictJsonDecoder())->decode($raw, 4096);
        } catch (ContractViolation $e) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        if (!$document instanceof stdClass|| count(get_object_vars($document)) !== 4 || !(($document->context ?? null) instanceof stdClass) || !is_string($document->audience ?? null)
            || !is_int($document->issued ?? null) || !is_int($document->expires ?? null)) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        $claims = $expected->claims();

        if (count(get_object_vars($document->context)) !== count($claims)) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }

        foreach ($claims as $key => $value) {
            if (($document->context->{$key} ?? null) !== $value) {
                throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
            }
        }

        if (!hash_equals($audience, $document->audience) || $document->issued < 1 || $document->issued > $now || $document->expires - $document->issued !== self::LIFETIME || $now >= $document->expires) {
            throw new ContractViolation('SUBMISSION_CONTEXT_INVALID');
        }
    }

    public function nonceAction(SubmissionContext $context, string $visitorScope): string 
    {
        return 'filemaker_forms_submit_v2:'.hash_hmac('sha256', json_encode($context->claims(), JSON_THROW_ON_ERROR)."\0".$this->audience($visitorScope), $this->key);
    }

    private function audience(string $scope): string
    {
        if (strlen($scope) < 32 || strlen($scope) > 512) {
            throw new InvalidArgumentException('A private server-resolved visitor scope is required.');
        }

        return hash_hmac('sha256', "visitor\0".$scope, $this->key);
    }

    private function clock(int $now): void
    {
        if ($now < 1 || $now > 9007199254740091) {
            throw new InvalidArgumentException('Invalid trusted submission clock.');
        }
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}