<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SubmissionBrowserScope
{
    public const LIFETIME = 86400;
    private readonly string $key;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('A private browser-scope secret is required.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:browser-scope:v1', $secret, true);
    }

    public function issue(int $now): string
    {
        $this->clock($now);

        $message = "b1.$now.".($now + self::LIFETIME).".".bin2hex(random_bytes(32));

        return $message.'.'.hash_hmac('sha256', $message, $this->key);
    }

    public function resolve(string $cookie, int $siteId, int $userId, string $sessionToken, int $now): string 
    {
        $this->clock($now);

        if ($siteId < 1 || $userId < 0 || strlen($sessionToken) > 512 || ($userId === 0 && $sessionToken !== '') || ($userId > 0 && $sessionToken === '')) {
            throw new InvalidArgumentException('Invalid trusted WordPress session context.');
        }

        if (strlen($cookie) > 256 || preg_match('/^b1\.([1-9][0-9]{0,15})\.([1-9][0-9]{0,15})\.([a-f0-9]{64})\.([a-f0-9]{64})$/D', $cookie, $parts) !== 1) {
            throw new ContractViolation('SUBMISSION_BROWSER_REQUIRED');
        }

        $message = "b1.$parts[1].$parts[2].$parts[3]";

        if (!hash_equals(hash_hmac('sha256', $message, $this->key), $parts[4])) {
            throw new ContractViolation('SUBMISSION_BROWSER_REQUIRED');
        }

        $issued = (int) $parts[1];
        $expires = (int) $parts[2];

        if ((string) $issued !== $parts[1] || (string) $expires !== $parts[2] || $issued > $now || $expires - $issued !== self::LIFETIME || $now >= $expires) {
            throw new ContractViolation('SUBMISSION_BROWSER_REQUIRED');
        }

        return hash_hmac('sha256', json_encode([$siteId, $parts[3], $userId, $sessionToken], JSON_THROW_ON_ERROR), $this->key);
    }

    private function clock(int $now): void
    {
        if ($now < 1 || $now > 9007199254654591) {
            throw new InvalidArgumentException('Invalid trusted browser-scope clock.');
        }
    }
}