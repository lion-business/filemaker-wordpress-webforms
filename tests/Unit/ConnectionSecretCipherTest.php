<?php

declare(strict_types=1);

use FileMakerForms\Connections\ConnectionSecretCipher;

it('encrypts credentials without changing their exact values', function(): void {
    $cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $username = 'FileMaker API';
    $password = "  pässword:with spaces\t";
    $first = $cipher->encrypt(1, $id, 1, $username, $password);
    $second = $cipher->encrypt(1, $id, 1, $username, $password);

    expect($first)->not->toBe($second);
    expect($first)->not->toContain($username, $password);
    expect($cipher->decrypt(1, $id, 1, $first))->toBe(['username' => $username, 'password' => $password]);
});

it('rejects ciphertext copied to another site connection or revision', function(): void {
    $cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $other = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $encrypted = $cipher->encrypt(1, $id, 1, 'api', 'private-password');

    foreach ([[2, $id, 1], [1, $other, 1], [1, $id, 2]] as $scope) {
        expect(fn() => $cipher->decrypt(...[...$scope, $encrypted]))->toThrow(RuntimeException::class, 'CONNECTION_SECRET_UNAVAILABLE');
    }
});

it('rejects tampering and a different encryption key', function(): void {
    $cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $encrypted = $cipher->encrypt(1, $id, 1, 'api', 'private-password');

    $binary = base64_decode(substr($encrypted, strlen('fmcred1.')), true);
    expect($binary)->toBeString();

    $last = strlen($binary) - 1;
    $binary[$last] = chr(ord($binary[$last]) ^ 1);
    $tampered = 'fmcred1.'.base64_encode($binary);

    expect(fn() => $cipher->decrypt(1, $id, 1, $tampered))->toThrow(RuntimeException::class, 'CONNECTION_SECRET_UNAVAILABLE');

    $otherKey = new ConnectionSecretCipher(str_repeat('x', 32));

    expect(fn() => $otherKey->decrypt(1, $id, 1, $encrypted))->toThrow(RuntimeException::class, 'CONNECTION_SECRET_UNAVAILABLE');
});

it('rejects malformed unsupported and oversized envelopes', function(): void {
    $cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    foreach (['', 'plaintext-password', 'fmcred2.'.base64_encode('unsupported'), 'fmcred1.***', 'fmcred1.'.base64_encode('short'), str_repeat('x', 16385)] as $envelope) {
        expect(fn() => $cipher->decrypt(1, $id, 1, $envelope))->toThrow(RuntimeException::class, 'CONNECTION_SECRET_UNAVAILABLE');
    }
});

it('rejects invalid trusted scopes and credentials', function(): void {
    $cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    foreach ([[0, $id, 1, 'api', 'password'], [1, 'invalid', 1, 'api', 'password'], [1, $id, 0, 'api', 'password'], [1, $id, 1, '', 'password'], [1, $id, 1, 'api:user', 'password'],
        [1, $id, 1, "api\nuser", 'password'], [1, $id, 1, 'api', ''], [1, $id, 1, 'api', "password\0"], [1, $id, 1, 'api', str_repeat('x', 4097)]] as $arguments) {
        expect(fn() => $cipher->encrypt(...$arguments))->toThrow(InvalidArgumentException::class);
    }
});

it('does not expose or serialize its encryption key', function(): void {
    $key = str_repeat('k', 32);
    $cipher = new ConnectionSecretCipher($key);

    ob_start();

    try {
        var_dump($cipher);
        $debug = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect($debug)->toContain('[redacted]');
    expect($debug)->not->toContain($key);
    expect(fn() => serialize($cipher))->toThrow(RuntimeException::class, 'CONNECTION_CIPHER_SERIALIZATION_FORBIDDEN');
    expect(fn() => new ConnectionSecretCipher('short'))->toThrow(InvalidArgumentException::class);
});