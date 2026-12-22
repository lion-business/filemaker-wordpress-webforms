<?php

declare(strict_types=1);

use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\DataApiTransport;

beforeEach(function(): void {
    $this->wire = new RecordingDataApiExecutor();
    $this->resolved = ['93.184.216.34'];
    $this->dnsCalls = 0;

    $this->transport = new DataApiTransport(new ConnectionNetworkPolicy(), function(string $host): array {
        $this->dnsCalls++;

        expect($host)->toBe('fm.example.com');

        return $this->resolved;
    }, Closure::fromCallable($this->wire));
});

it('pins the connection while retaining the original HTTPS hostname', function(): void {
    $result = dataApiTransportRequest($this->transport);

    expect($result['status'])->toBe(200);
    expect($this->dnsCalls)->toBe(1);
    expect($this->wire->calls)->toBe(1);

    $options = $this->wire->options;

    expect($options[CURLOPT_URL])->toBe('https://fm.example.com/fmi/data/v2/databases/Test/sessions');
    expect($options[CURLOPT_CONNECT_TO])->toBe(['fm.example.com:443:93.184.216.34:443']);
    expect($options[CURLOPT_SSL_VERIFYPEER])->toBeTrue();
    expect($options[CURLOPT_SSL_VERIFYHOST])->toBe(2);
    expect($options[CURLOPT_FOLLOWLOCATION])->toBeFalse();
    expect($options[CURLOPT_PROXY])->toBe('');
    expect($options[CURLOPT_NOPROXY])->toBe('*');
});

it('rejects mixed DNS answers before transmitting credentials', function(): void {
    $this->resolved = ['93.184.216.34', '10.0.0.1'];

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
    expect($this->wire->calls)->toBe(0);
});

it('rejects an unauthorized port before resolving the hostname', function(): void {
    expect(fn() => dataApiTransportRequest($this->transport, ['baseUrl' => 'https://fm.example.com:8443']))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');
    expect($this->dnsCalls)->toBe(0);
    expect($this->wire->calls)->toBe(0);
});

it('rejects redirects without another request', function(): void {
    $this->wire->status = 302;
    $this->wire->headers['Location'] = 'https://other.example.com';

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_REDIRECT_DENIED');
    expect($this->wire->calls)->toBe(1);
});

it('aborts oversized response bodies', function(): void {
    $this->wire->chunks = [str_repeat('x', DataApiTransport::MAX_RESPONSE_BYTES), 'x',];

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_RESPONSE_TOO_LARGE');
    expect($this->wire->calls)->toBe(1);
});

it('aborts oversized response headers', function(): void {
    $this->wire->headers['X-Noise'] = str_repeat('x', DataApiTransport::MAX_HEADER_BYTES);

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_RESPONSE_HEADERS_TOO_LARGE');
});

it('rejects compressed responses and duplicate protocol headers', function(): void {
    $this->wire->headers['Content-Encoding'] = 'gzip';

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_RESPONSE_INVALID');

    unset($this->wire->headers['Content-Encoding']);
    $this->wire->extraHeaderLines = ["Content-Type: application/json\r\n"];

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_RESPONSE_INVALID');
});

it('rejects malformed JSON and unexpected peers', function(): void {
    $this->wire->chunks = ['{'];

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_RESPONSE_INVALID');

    $this->wire->chunks = ['{"response":{}}'];
    $this->wire->ip = '10.0.0.1';

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_PEER_MISMATCH');
});

it('does not retry an incomplete request', function(): void {
    $this->wire->complete = false;

    expect(fn() => dataApiTransportRequest($this->transport))->toThrow(RuntimeException::class, 'CONNECTION_TRANSPORT_FAILED');
    expect($this->wire->calls)->toBe(1);
});

it('returns a bounded unauthorized response for the session layer', function(): void {
    $this->wire->status = 401;

    $result = dataApiTransportRequest($this->transport);

    expect($result['status'])->toBe(401);
    expect($this->wire->calls)->toBe(1);
});

it('rejects unsafe requests before DNS or transmission', function(): void {
    foreach ([
        ['path' => '//other.example.com/'],
        ['path' => '/fmi/data/v2/databases/../sessions'],
        ['path' => '/fmi/data/v2/databases/%2e%2e/sessions'],
        ['path' => '/fmi/data/v2/databases/Test/sessions?extra=1'],
        ['authorization' => "Bearer token\r\nX-Injected: value"],
        ['method' => 'TRACE'],
        ['body' => str_repeat('x', DataApiTransport::MAX_REQUEST_BYTES + 1)]
    ] as $changes) {
        expect(fn() => dataApiTransportRequest($this->transport, $changes))->toThrow(InvalidArgumentException::class);
    }

    expect($this->dnsCalls)->toBe(0);
    expect($this->wire->calls)->toBe(0);
});

it('does not accept arbitrary query parameters or script parameters on other endpoints', function(): void {
    foreach ([
        ['path' => '/fmi/data/v2/databases/Test/layouts', 'query' => ['script.param' => 'value']],
        ['path' => '/fmi/data/v2/databases/Test/layouts/API/script/Generate', 'query' => ['script' => 'Other']]
    ] as $changes) {
        expect(fn() => dataApiTransportRequest($this->transport, array_replace(['method' => 'GET', 'body' => ''], $changes)))->toThrow(InvalidArgumentException::class);
    }

    expect($this->dnsCalls)->toBe(0);
    expect($this->wire->calls)->toBe(0);
});