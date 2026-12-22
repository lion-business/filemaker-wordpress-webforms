<?php

declare(strict_types=1);

it('enforces the admin action boundary', function(array $input, array $expected): void {
    expect(function_exists('proc_open'))->toBeTrue();

    $fixture = dirname(__DIR__).'/Fixtures/WordPress/AdminAuthorizationProbe.php';
    $process = proc_open([PHP_BINARY, '-n', $fixture, json_encode($input, JSON_THROW_ON_ERROR),], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    expect(is_resource($process))->toBeTrue();

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $status = proc_close($process);

    expect($status)->toBe(0);
    expect($stderr)->toBe('');
    expect(json_decode($stdout, true, 32, JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
    'valid POST including nonce age 2' => [
        ['method' => 'POST', 'allowed' => true, 'post' => ['_wpnonce' => 'valid-nonce']],
        ['status' => 200, 'permission_calls' => 1, 'nonce_calls' => 1]
    ],
    'GET never reaches capability or nonce checks' => [
        ['method' => 'GET', 'allowed' => true, 'post' => ['_wpnonce' => 'valid-nonce']],
        ['status' => 405, 'permission_calls' => 0, 'nonce_calls' => 0]
    ],
    'array-shaped method' => [
        ['method' => ['POST'], 'allowed' => true, 'post' => []],
        ['status' => 405, 'permission_calls' => 0, 'nonce_calls' => 0]
    ],
    'insufficient capability' => [
        ['method' => 'POST', 'allowed' => false, 'post' => ['_wpnonce' => 'valid-nonce']],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 0]
    ],
    'query nonce alone is insufficient' => [
        ['method' => 'POST', 'allowed' => true, 'post' => []],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 0]
    ],
    'empty nonce' => [
        ['method' => 'POST', 'allowed' => true, 'post' => ['_wpnonce' => '']],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 0]
    ],
    'array-shaped nonce' => [
        ['method' => 'POST', 'allowed' => true, 'post' => ['_wpnonce' => ['valid-nonce']]],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 0]
    ],
    'oversized nonce' => [
        ['method' => 'POST', 'allowed' => true, 'post' => ['_wpnonce' => str_repeat('x', 129)]],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 0]
    ],
    'invalid nonce' => [
        ['method' => 'POST', 'allowed' => true, 'post' => ['_wpnonce' => 'invalid']],
        ['status' => 403, 'permission_calls' => 1, 'nonce_calls' => 1]
    ]
]);