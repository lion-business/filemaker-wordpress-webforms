<?php

declare(strict_types=1);

use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;

beforeEach(function(): void {
    $this->wire = new QueuedDataApiExecutor([]);
    $this->id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    $this->client = new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($this->wire), protocol: 'odata'));
    $this->credentials = [$this->id, 'https://fm.example.com', 'tester', 'test-password'];
});

it('discovers files and tables without following returned URLs', function(): void {
    $this->wire->replies = [
        [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"value":[{"name":"Forms File","url":"https://other.example/private"}]}'
        ],
        [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"value":[{"name":"Public Requests","kind":"EntitySet","url":"Public Requests"}]}'
        ]
    ];

    expect($this->client->files(...$this->credentials))->toBe(['Forms File']);
    expect($this->client->tables(...[...$this->credentials, 'Forms File']))->toBe(['Public Requests']);
    expect(array_column($this->wire->requests, CURLOPT_URL))->toBe(['https://fm.example.com/fmi/odata/v4', 'https://fm.example.com/fmi/odata/v4/Forms%20File']);
    expect($this->wire->requests[0][CURLOPT_CONNECT_TO])->toBe(['fm.example.com:443:93.184.216.34:443']);
});

it('sends script parameters only in the POST body', function(): void {
    $this->wire->replies = [['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"scriptResult":{"code":0,"resultParameter":"catalogue"}}']];

    $parameter = '{"text":"été","choices":["a","b"]}';

    expect($this->client->script(...[...$this->credentials, 'Forms File', 'SyncForms', $parameter]))->toBe('catalogue');

    $request = $this->wire->requests[0];

    expect($request[CURLOPT_CUSTOMREQUEST])->toBe('POST');
    expect($request[CURLOPT_URL])->toBe('https://fm.example.com/fmi/odata/v4/Forms%20File/Script.SyncForms');
    expect(json_decode($request[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR))->toBe(['scriptParameterValue' => $parameter]);
});

it('distinguishes an omitted script parameter from an empty string', function(): void {
    $reply = ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"scriptResult":{"code":0,"resultParameter":""}}'];

    $this->wire->replies = [$reply, $reply];
    $this->client->script(...[...$this->credentials, 'Forms', 'SyncForms']);
    $this->client->script(...[...$this->credentials, 'Forms', 'SyncForms', '']);

    expect($this->wire->requests[0][CURLOPT_POSTFIELDS])->toBe('');
});

it('separates authentication, HTTP and script failures', function(): void {
    foreach ([
        [401, '{}', 'CONNECTION_AUTHENTICATION_FAILED'],
        [500, '{}', 'ODATA_REQUEST_FAILED'],
        [200, '{"scriptResult":{"code":3,"resultParameter":""}}', 'ODATA_SCRIPT_FAILED'],
        [200, '{"scriptResult":{"code":"0","resultParameter":""}}', 'ODATA_SCRIPT_RESPONSE_INVALID'],
        [200, '{"scriptResult":{"code":0,"resultParameter":false}}', 'ODATA_SCRIPT_RESULT_INVALID'],
    ] as [$status, $body, $error]) {
        $this->wire->replies = [['status' => $status, 'headers' => ['Content-Type' => 'application/json'], 'body' => $body]];

        expect(fn() => $this->client->script(...[...$this->credentials, 'Forms', 'SyncForms']))->toThrow(RuntimeException::class, $error);
    }

    expect($this->wire->requests)->toHaveCount(5);
});

it('creates one record with typed mapped values and returns its evidence', function(): void {
    $this->wire->replies = [['status' => 201, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"ROWID":42,"Name":"été","Count":2,"Active":true}']];

    $fields = ['Name' => 'été', 'Count' => 2, 'Active' => true];
    $reply = $this->client->create(...[...$this->credentials, 'Forms File', 'Requests', $fields]);

    expect($reply['status'])->toBe(201);
    expect($this->wire->requests)->toHaveCount(1);

    $request = $this->wire->requests[0];

    expect($request[CURLOPT_URL])->toBe('https://fm.example.com/fmi/odata/v4/Forms%20File/Requests');
    expect(json_decode($request[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR))->toBe($fields);
});

it('does not retry an uncertain write', function(): void {
    expect(fn() => $this->client->create(...[...$this->credentials, 'Forms', 'Requests', ['Name' => 'test']]))->toThrow(RuntimeException::class, 'CONNECTION_TRANSPORT_FAILED');
    expect($this->wire->requests)->toHaveCount(1);
});

it('rejects unsafe configuration and record bodies before transmission', function(): void {
    foreach ([
        ['../Forms', 'Requests', ['Name' => 'test']],
        ['Forms', 'Script.SyncForms', ['Name' => 'test']],
        ['Forms', 'Requests', []],
        ['Forms', 'Requests', ['ROWID' => 12]],
        ['Forms', 'Requests', ['Name' => ['nested']]],
        ['Forms', 'Requests', ['Name@odata.bind' => 'other']]
    ] as [$database, $table, $fields]) {
        expect(fn() => $this->client->create(...[...$this->credentials, $database, $table, $fields]))->toThrow(InvalidArgumentException::class);
    }

    foreach (['1Sync', 'Sync/Forms', 'Sync&Forms'] as $script) {
        expect(fn() => $this->client->script(...[...$this->credentials, 'Forms', $script]))->toThrow(InvalidArgumentException::class);
    }

    expect($this->wire->requests)->toBe([]);
});

it('rejects incomplete and ambiguous discovery documents', function(): void {
    foreach ([
        ['{"value":{}}', RuntimeException::class, 'ODATA_DISCOVERY_RESPONSE_INVALID'],
        ['{"value":[{"name":"Forms"},{"name":"Forms"}]}', RuntimeException::class, 'ODATA_DISCOVERY_RESPONSE_INVALID'],
        ['{"value":[{"name":"../Forms"}]}', InvalidArgumentException::class, 'ODATA_CONFIGURATION_INVALID'],
        ['{"value":[],"@odata.nextLink":"https://other.example/next"}', RuntimeException::class, 'ODATA_DISCOVERY_RESPONSE_INVALID'],
        ['{"value":[{"url":"Forms"}]}', RuntimeException::class, 'ODATA_DISCOVERY_RESPONSE_INVALID']
    ] as [$body, $exception, $message]) {
        $this->wire->replies = [['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => $body]];

        expect(fn() => $this->client->files(...$this->credentials))->toThrow($exception, $message);
    }

    expect($this->wire->requests)->toHaveCount(5);
});

it('keeps the default transport restricted to Data API', function(): void {
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($this->wire));

    expect(fn() => $transport->request($this->id, 'https://fm.example.com', 'GET', '/fmi/odata/v4', 'Basic '.base64_encode('tester:test-password')))->toThrow(InvalidArgumentException::class);
    expect($this->wire->requests)->toBe([]);
});

it('rejects query injection and mutation endpoints outside the allowed shape', function(): void {
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($this->wire), protocol: 'odata');

    foreach ([['GET', '/fmi/odata/v4?extra=1', []], ['POST', '/fmi/odata/v4/Forms', []], ['DELETE', '/fmi/odata/v4/Forms/Requests', []], ['GET', '/fmi/odata/v4/Forms', ['$filter' => 'true']], ['GET', '/fmi/odata/v4/Forms/%2e%2e', []]] as [$method, $path, $query]) {
        expect(fn() => $transport->request($this->id, 'https://fm.example.com', $method, $path, 'Basic '.base64_encode('tester:test-password'), '', $query))->toThrow(InvalidArgumentException::class);
    }

    expect($this->wire->requests)->toBe([]);
});