<?php

declare(strict_types=1);

use FileMakerForms\Connections\ConnectionNetworkPolicy;

beforeEach(function(): void {
    $this->connectionId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
});

it('authorizes public HTTPS destinations and normalizes addresses', function(): void {
    $policy = new ConnectionNetworkPolicy();
    $target = $policy->authorize($this->connectionId, 'https://FM.EXAMPLE.COM:443/', ['2606:4700:4700:0000:0000:0000:0000:1111', '93.184.216.34', '93.184.216.34']);

    expect($target)->toBe(['origin' => 'https://fm.example.com', 'host' => 'fm.example.com', 'port' => 443, 'addresses' => ['2606:4700:4700::1111', '93.184.216.34']]);
});

it('rejects private and special-purpose addresses by default', function(string $address): void {
    $policy = new ConnectionNetworkPolicy();

    expect(fn() => $policy->authorize($this->connectionId, 'https://fm.example.com', [$address]))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
})->with([
    '0.0.0.0',
    '10.1.2.3',
    '100.64.0.1',
    '127.0.0.1',
    '169.254.169.254',
    '172.16.0.1',
    '192.0.0.1',
    '192.0.2.1',
    '192.88.99.1',
    '192.168.1.1',
    '198.18.0.1',
    '198.51.100.1',
    '203.0.113.1',
    '224.0.0.1',
    '255.255.255.255',
    '::',
    '::1',
    '::ffff:127.0.0.1',
    '64:ff9b::a00:1',
    'fc00::1',
    'fe80::1',
    'ff02::1',
    '2001:db8::1',
    '2002:7f00:1::',
    '3fff::1'
]);

it('rejects a mixed public and private DNS answer', function(): void {
    $policy = new ConnectionNetworkPolicy();

    expect(fn() => $policy->authorize($this->connectionId, 'https://fm.example.com', ['93.184.216.34', '10.1.2.3']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
});

it('requires an explicit rule for a nonstandard port', function(): void {
    $policy = new ConnectionNetworkPolicy();

    expect(fn() => $policy->authorize($this->connectionId, 'https://fm.example.com:8443', ['93.184.216.34']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');

    $allowed = new ConnectionNetworkPolicy([$this->connectionId => ['origin' => 'https://fm.example.com:8443', 'addresses' => ['93.184.216.34']]]);

    expect($allowed->authorize($this->connectionId, 'https://fm.example.com:8443', ['93.184.216.34'])['port'])->toBe(8443);
});

it('allows an internal server only within its exact connection rule', function(): void {
    $policy = new ConnectionNetworkPolicy([$this->connectionId => ['origin' => 'https://filemaker.internal:8443', 'addresses' => ['192.168.10.20']]]);

    expect($policy->authorize($this->connectionId, 'https://filemaker.internal:8443', ['192.168.10.20'])['addresses'])->toBe(['192.168.10.20']);

    foreach ([
        [
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'https://filemaker.internal:8443',
            ['192.168.10.20']
        ],
        [
            $this->connectionId,
            'https://other.internal:8443',
            ['192.168.10.20']
        ],
        [
            $this->connectionId,
            'https://filemaker.internal:9443',
            ['192.168.10.20']
        ],
        [
            $this->connectionId,
            'https://filemaker.internal:8443',
            ['192.168.10.21']
        ],
        [
            $this->connectionId,
            'https://filemaker.internal:8443',
            ['192.168.10.20', '93.184.216.34']
        ],
    ] as $arguments) {
        expect(fn() => $policy->authorize(...$arguments))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
    }
});

it('does not permit loopback or metadata destinations through an allowlist', function(): void {
    foreach (['127.0.0.1', '169.254.169.254', '::1'] as $address) {
        expect(fn () => new ConnectionNetworkPolicy([$this->connectionId => ['origin' => 'https://filemaker.internal', 'addresses' => [$address]]]))->toThrow(InvalidArgumentException::class, 'CONNECTION_NETWORK_CONFIGURATION_INVALID');
    }
});

it('requires literal origins to match the resolved addresses', function(): void {
    $policy = new ConnectionNetworkPolicy();

    expect($policy->authorize($this->connectionId, 'https://93.184.216.34', ['93.184.216.34'])['host'])->toBe('93.184.216.34');
    expect(fn() => $policy->authorize($this->connectionId, 'https://93.184.216.34', ['1.1.1.1']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
});

it('rejects malformed or unbounded resolver results', function(): void {
    $policy = new ConnectionNetworkPolicy();
    foreach ([[], ['invalid'], ['127.1'], ['2130706433'], ['fe80::1%eth0'], [null], ['address' => '93.184.216.34'], array_fill(0, 17, '93.184.216.34')] as $addresses) {
        expect(fn() => $policy->authorize($this->connectionId, 'https://fm.example.com', $addresses))->toThrow(InvalidArgumentException::class);
    }
});

it('rejects unsafe URL syntax', function(): void {
    $policy = new ConnectionNetworkPolicy();

    foreach (['http://fm.example.com', 'https://user:password@fm.example.com', 'https://fm.example.com/path', 'https://fm.example.com?query=1', 'https://fm.example.com#fragment', 'https://fm.example.com:0',
        'https://fm.example.com:65536', 'https://127.1', 'https://2130706433', 'https://0x7f000001'] as $url) {
        expect(fn() => $policy->authorize($this->connectionId, $url, ['93.184.216.34']))->toThrow(InvalidArgumentException::class);
    }
});

it('handles IPv4 private-range boundaries correctly', function(): void {
    $policy = new ConnectionNetworkPolicy();

    foreach (['100.63.255.255', '100.128.0.0', '172.15.255.255', '172.32.0.0', '192.167.255.255', '192.169.0.0'] as $address) {
        expect($policy->authorize($this->connectionId, 'https://fm.example.com', [$address])['addresses'])->toBe([$address]);
    }
});

it('applies saved rules only to their connection and checks every resolved address', function(): void {
    $id = $this->connectionId;
    $saved = ['origin' => 'https://fm.internal:8443', 'addresses' => ['192.168.10.20']];
    $policy = new ConnectionNetworkPolicy([], static fn(string $requested): ?array => $requested === $id ? $saved : null);

    expect($policy->destination($id, $saved['origin'])['port'])->toBe(8443);
    expect($policy->authorize($id, $saved['origin'], ['192.168.10.20'])['addresses'])->toBe(['192.168.10.20']);

    expect(fn() => $policy->authorize($id, $saved['origin'], ['192.168.10.20', '192.168.10.21']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
    expect(fn() => $policy->authorize('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $saved['origin'], ['192.168.10.20']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
});

it('intersects saved addresses with hosting restrictions', function(): void {
    $id = $this->connectionId;
    $origin = 'https://fm.internal:8443';
    $deployment = [$id => ['origin' => $origin, 'addresses' => ['192.168.10.20', '192.168.10.21']]];
    $policy = new ConnectionNetworkPolicy($deployment, static fn(string $requested): array => ['origin' => $origin, 'addresses' => ['192.168.10.20', '192.168.10.22']]);

    expect($policy->authorize($id, $origin, ['192.168.10.20'])['addresses'])->toBe(['192.168.10.20']);

    foreach (['192.168.10.21', '192.168.10.22'] as $ip) {
        expect(fn() => $policy->authorize($id, $origin, [$ip]))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
    }
});