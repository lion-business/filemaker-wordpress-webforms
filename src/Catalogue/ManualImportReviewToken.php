<?php
declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class ManualImportReviewToken
{
    public const LIFETIME = 900;
    private readonly string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private import-review secret is required.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:manual-import-review:v1', $secret, true);
    }

    public function issue(int $siteId, string $actorScope, string $sourceId, int $generation, string $json, string $planDigest, int $now): string 
    {
        $this->trusted($siteId, $actorScope, $sourceId, $json, $now);

        if ($generation < 0 || $generation >= 9007199254740991 || preg_match('/^[a-f0-9]{64}$/D', $planDigest) !== 1) {
            throw new InvalidArgumentException('Invalid trusted import preview.');
        }

        $payload = json_encode([
            'site' => $siteId,
            'actor' => $this->actor($actorScope),
            'source' => $sourceId,
            'generation' => $generation,
            'json' => hash('sha256', $json),
            'plan' => $planDigest,
            'issued' => $now,
            'expires' => $now + self::LIFETIME
        ], JSON_THROW_ON_ERROR);

        $message = 'i1.'.$this->encode($payload);

        return $message.'.'.hash_hmac('sha256', $message, $this->key);
    }

    /** @return array{generation: int, plan: string} */
    public function verify(string $token, int $siteId, string $actorScope, string $sourceId, string $json, int $now): array 
    {
        $this->trusted($siteId, $actorScope, $sourceId, $json, $now);

        if (strlen($token) > 2048 || preg_match('/^i1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $token, $p) !== 1 || !hash_equals(hash_hmac('sha256', 'i1.'.$p[1], $this->key), $p[2])) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        $raw = base64_decode(strtr($p[1], '-_', '+/'), true);

        if ($raw === false || $this->encode($raw) !== $p[1]) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        try {
            $d = (new StrictJsonDecoder())->decode($raw, 2048);
        } catch (ContractViolation) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        if (!$d instanceof stdClass || count(get_object_vars($d)) !== 8 || ($d->site ?? null) !== $siteId || ($d->source ?? null) !== $sourceId || !is_string($d->actor ?? null)
            || !is_string($d->json ?? null) || !is_string($d->plan ?? null) || preg_match('/^[a-f0-9]{64}$/D', $d->plan) !== 1 || !is_int($d->generation ?? null) || $d->generation < 0
            || $d->generation >= 9007199254740991 || !is_int($d->issued ?? null) || !is_int($d->expires ?? null)) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        if (!hash_equals($this->actor($actorScope), $d->actor) || !hash_equals(hash('sha256', $json), $d->json) || $d->issued < 1 || $d->issued > $now || $d->expires - $d->issued !== self::LIFETIME
            || $now >= $d->expires) { 
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        return ['generation' => $d->generation, 'plan' => $d->plan];
    }

    private function trusted(int $siteId, string $scope, string $sourceId, string $json, int $now): void 
    {
        if ($siteId < 1 || strlen($scope) < 32 || strlen($scope) > 512 || !CanonicalFormRecord::isUuid($sourceId) || $now < 1 || $now > 9007199254740091) {
            throw new InvalidArgumentException('Invalid trusted review context.');
        }

        if (strlen($json) > StrictJsonDecoder::MAX_BYTES) {
            throw new ContractViolation('JSON_TOO_LARGE');
        }
    }

    private function actor(string $scope): string
    {
        return hash_hmac('sha256', "actor\0".$scope, $this->key);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}