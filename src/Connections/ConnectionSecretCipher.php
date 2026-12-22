<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class ConnectionSecretCipher
{
    private const PREFIX = 'fmcred1.';
    private const MAX_ENVELOPE_BYTES = 16384;

    public function __construct(private readonly string $key)
    {
        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt') || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
            throw new RuntimeException('CONNECTION_CRYPTO_UNAVAILABLE');
        }

        if (strlen($key) !== 32) {
            throw new InvalidArgumentException('CONNECTION_ENCRYPTION_KEY_INVALID');
        }
    }

    public static function fromWordPress(): self
    {
        $keys = [];

        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY'] as $name) {
            $value = defined($name) ? constant($name) : null;

            if (!is_string($value) || strlen($value) < 32 || str_contains($value, 'put your unique phrase here')) {
                throw new RuntimeException('CONNECTION_DEPLOYMENT_KEYS_REQUIRED');
            }

            $keys[] = $value;
        }

        if (hash_equals($keys[0], $keys[1])) {
            throw new RuntimeException('CONNECTION_DEPLOYMENT_KEYS_REQUIRED');
        }

        return new self(hash_hkdf('sha256', $keys[0]."\0".$keys[1], 32, 'filemaker-forms:connection-credentials:v1'));
    }

    public function encrypt(int $siteId, string $connectionId, int $revision, string $username, string $password): string 
    {
        $scope = $this->scope($siteId, $connectionId, $revision);
        $this->validateCredentials($username, $password);

        try {
            $json = json_encode(['username' => $username, 'password' => $password], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $encrypted = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($json, $scope, $nonce, $this->key);

            return self::PREFIX.base64_encode($nonce.$encrypted);
        } catch (Throwable) {
            throw new RuntimeException('CONNECTION_SECRET_ENCRYPTION_FAILED');
        }
    }

    /** @return array{username: string, password: string} */
    public function decrypt(int $siteId, string $connectionId, int $revision, string $envelope): array 
    {
        $scope = $this->scope($siteId, $connectionId, $revision);

        if (strlen($envelope) > self::MAX_ENVELOPE_BYTES || !str_starts_with($envelope, self::PREFIX)) {
            throw new RuntimeException('CONNECTION_SECRET_UNAVAILABLE');
        }

        $encoded = substr($envelope, strlen(self::PREFIX));
        $binary = base64_decode($encoded, true);
        $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $tagBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

        if ($binary === false || base64_encode($binary) !== $encoded || strlen($binary) < $nonceBytes + $tagBytes) {
            throw new RuntimeException('CONNECTION_SECRET_UNAVAILABLE');
        }

        try {
            $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($binary, $nonceBytes), $scope, substr($binary, 0, $nonceBytes), $this->key);

            if ($json === false) {
                throw new RuntimeException('CONNECTION_SECRET_UNAVAILABLE');
            }

            $values = json_decode($json, true, 4, JSON_THROW_ON_ERROR);

            if (!is_array($values) || count($values) !== 2 || !is_string($values['username'] ?? null) || !is_string($values['password'] ?? null)) {
                throw new RuntimeException('CONNECTION_SECRET_UNAVAILABLE');
            }

            $this->validateCredentials($values['username'], $values['password']);

            return ['username' => $values['username'], 'password' => $values['password']];
        } catch (Throwable) {
            throw new RuntimeException('CONNECTION_SECRET_UNAVAILABLE');
        }
    }

    /** @return array{key: string} */
    public function __debugInfo(): array
    {
        return ['key' => '[redacted]'];
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new RuntimeException('CONNECTION_CIPHER_SERIALIZATION_FORBIDDEN');
    }

    private function scope(int $siteId, string $connectionId, int $revision): string 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($connectionId) || $revision < 1 || $revision > 9007199254740991) {
            throw new InvalidArgumentException('CONNECTION_SECRET_SCOPE_INVALID');
        }

        return "filemaker-forms:credentials:v1:$siteId:$connectionId:$revision";
    }

    private function validateCredentials(string $username, string $password): void 
    {
        if (trim($username) === '' || strlen($username) > 512 || str_contains($username, ':') || preg_match('/[\x00-\x1f\x7f]/', $username) !== 0 || preg_match('//u', $username) !== 1 || $password === ''
            || strlen($password) > 4096 || str_contains($password, "\0") || preg_match('//u', $password) !== 1) {
            throw new InvalidArgumentException('CONNECTION_CREDENTIALS_INVALID');
        }
    }
}