<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Connections\ConnectionAdminWorkflow;
use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\ConnectionProbe;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiDiscovery;
use FileMakerForms\Connections\DataApiScriptRunner;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;
use FileMakerForms\Connections\ODataDiscovery;
use FileMakerForms\Connections\OdbcSettings;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiRecordDelivery;

beforeEach(function(): void {
    $this->oldUser = get_current_user_id();
    $GLOBALS['fm_access_test_users'] = [];
    wp_set_current_user(wordpressAccessUser('administrator'));

    $this->prefix = 'fmwt_'.bin2hex(random_bytes(6)).'_';
    $this->db = new CatalogueConnection();
    ConnectionSchema::install($this->db, $this->prefix);
    $this->table = ConnectionSchema::table($this->prefix);

    $this->cipher = new ConnectionSecretCipher(str_repeat('k', 32));
    $this->store = new ConnectionStore($this->db, $this->prefix, fn(): ConnectionSecretCipher => $this->cipher);
    $this->factoryCalls = 0;
    $this->workflow = new ConnectionAdminWorkflow(function(): ConnectionStore {
        $this->factoryCalls++;

        return $this->store;
    });

    $this->httpCalls = 0;
    $this->httpFilter = function() {
        $this->httpCalls++;

        return new WP_Error('UNEXPECTED_CONNECTION_SAVE_HTTP');
    };

    add_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);
});

afterEach(function(): void {
    remove_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);

    if (isset($this->prefix, $this->db) && str_starts_with($this->prefix, 'fmwt_')) {
        foreach (['fm_form_sources', 'fm_form_definitions', 'fm_form_legacy_map', 'fm_form_targets'] as $suffix) {
            $dependencyTable = $this->prefix.$suffix;
            $this->db->run("DROP TABLE IF EXISTS `{$dependencyTable}`");
        }

        $table = ConnectionSchema::table($this->prefix);
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    wp_set_current_user(0);
    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    if (isset($this->db)) {
        $this->db->close();
    }
});

it('stores only encrypted credentials and returns redacted summaries', function(): void {
    $saved = connectionWorkflowSave($this->workflow);

    expect($saved['revision'])->toBe(1);
    expect($saved['has_credentials'])->toBeTrue();

    $row = $this->db->rows("SELECT * FROM `{$this->table}`")[0];

    expect($row['secret_box'])->toStartWith('fmcred1.');
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('private-api-user', 'private-api-password');
    expect($this->cipher->decrypt(get_current_blog_id(), $saved['id'], 1, $row['secret_box']))->toBe(['username' => 'private-api-user', 'password' => ' private-api-password ']);

    $found = $this->workflow->find($saved['id']);
    $page = $this->workflow->page();

    expect($found)->toBe($saved);
    expect($page['items'])->toBe([$saved]);
    expect($page['next'])->toBeNull();
    expect(json_encode([$saved, $found, $page], JSON_THROW_ON_ERROR))->not->toContain('private-api-user', 'private-api-password', 'secret_box', 'fmcred1.');
    expect($this->httpCalls)->toBe(0);
});

it('keeps credentials by re-encrypting them for the next revision', function(): void {
    $first = connectionWorkflowSave($this->workflow);
    $oldBox = $this->db->scalar("SELECT secret_box FROM `{$this->table}`");
    $second = connectionWorkflowSave($this->workflow, ['id' => $first['id'], 'revision' => '1', 'name' => 'Renamed connection', 'secret_action' => 'keep', 'username' => '', 'password' => '']);
    $newBox = $this->db->scalar("SELECT secret_box FROM `{$this->table}`");

    expect($second['revision'])->toBe(2);
    expect($newBox)->not->toBe($oldBox);
    expect($this->cipher->decrypt(get_current_blog_id(), $first['id'], 2, $newBox)['password'])->toBe(' private-api-password ');
    expect(fn() => $this->cipher->decrypt(get_current_blog_id(), $first['id'], 2, $oldBox))->toThrow(RuntimeException::class, 'CONNECTION_SECRET_UNAVAILABLE');
});

it('replaces and clears credentials deliberately', function(): void {
    $first = connectionWorkflowSave($this->workflow);
    $second = connectionWorkflowSave($this->workflow, ['id' => $first['id'], 'revision' => '1', 'password' => 'replacement-password']);

    expect($second['revision'])->toBe(2);

    $box = $this->db->scalar("SELECT secret_box FROM `{$this->table}`");

    expect($this->cipher->decrypt(get_current_blog_id(), $first['id'], 2, $box)['password'])->toBe('replacement-password');

    $cleared = connectionWorkflowSave($this->workflow, ['id' => $first['id'], 'revision' => '2', 'enabled' => '0', 'secret_action' => 'clear', 'username' => '', 'password' => '']);

    expect($cleared['has_credentials'])->toBeFalse();
    expect($cleared['enabled'])->toBeFalse();

    $row = $this->db->rows("SELECT secret_box FROM `{$this->table}`")[0];
    expect($row['secret_box'])->toBe('');
});

it('rejects stale changes without altering committed configuration', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $before = $this->db->rows("SELECT * FROM `{$this->table}`");

    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '0', 'name' => 'Stale change']))->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');
    expect($this->db->rows("SELECT * FROM `{$this->table}`"))->toBe($before);
});

it('requires explicit credential replacement when the server changes', function(): void {
    $saved = connectionWorkflowSave($this->workflow);

    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'base_url' => 'https://other.example.test', 'secret_action' => 'keep', 'username' => '', 'password' => '']))
        ->toThrow(ContractViolation::class, 'CONNECTION_CREDENTIAL_REVIEW_REQUIRED');
    expect($this->workflow->find($saved['id'])['revision'])->toBe(1);
});

it('does not enable a connection without credentials', function(): void {
    expect(fn() => connectionWorkflowSave($this->workflow, ['secret_action' => 'clear', 'username' => '', 'password' => '']))->toThrow(ContractViolation::class, 'CONNECTION_CREDENTIALS_REQUIRED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('0');
});

it('isolates reads and updates by site', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $otherSite = get_current_blog_id() + 1;

    expect($this->store->find($otherSite, $saved['id']))->toBeNull();
    expect($this->store->page($otherSite)['items'])->toBe([]);
    expect(fn() => $this->store->save($otherSite, $saved['id'], 1, 'Other site', 'https://fm.example.test', false, 'clear'))->toThrow(ContractViolation::class, 'CONNECTION_UNAVAILABLE');
    expect($this->workflow->find($saved['id']))->toBe($saved);
});

it('denies unauthorized access before opening storage', function(): void {
    foreach ([0, wordpressAccessUser('editor')] as $userId) {
        wp_set_current_user($userId);

        expect(fn() => $this->workflow->page())->toThrow(RuntimeException::class);
        expect(fn() => connectionWorkflowSave($this->workflow))->toThrow(RuntimeException::class);
    }

    expect($this->factoryCalls)->toBe(0);
});

it('rejects incorrect methods and nonces before opening storage', function(): void {
    expect(fn() => $this->workflow->save('GET', wp_create_nonce(ConnectionAdminWorkflow::ACTION), connectionTestInput()))->toThrow(RuntimeException::class, 'METHOD_NOT_ALLOWED');
    expect(fn() => $this->workflow->save('POST', 'forged', connectionTestInput()))->toThrow(RuntimeException::class, 'INVALID_NONCE');
    expect($this->factoryCalls)->toBe(0);
});

it('rejects unsafe URL syntax without storing a connection', function(): void {
    foreach (['http://fm.example.test', 'https://user:password@fm.example.test', 'https://fm.example.test/path', 'https://fm.example.test?query=1', 'https://fm.example.test#fragment',
        "https://fm.example.test\n", 'https://fm.example.test:0'] as $url) {
        expect(fn() => connectionWorkflowSave($this->workflow, ['base_url' => $url]))->toThrow(InvalidArgumentException::class);
    }

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('0');
    expect($this->httpCalls)->toBe(0);
});

it('preserves existing connections when installation is repeated', function(): void {
    connectionWorkflowSave($this->workflow);
    $before = $this->db->rows("SELECT * FROM `{$this->table}`");

    ConnectionSchema::install($this->db, $this->prefix);

    expect($this->db->rows("SELECT * FROM `{$this->table}`"))->toBe($before);
});

it('tests authentication and logout without requesting records or scripts', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('test-session-token'), dataApiProtocolReply()]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);
    $result = connectionWorkflowTest($workflow, $saved['id']);

    expect($result['authenticated'])->toBeTrue();
    expect($result['logout_confirmed'])->toBeTrue();
    expect($wire->requests)->toHaveCount(2);
    expect($wire->requests[0][CURLOPT_CUSTOMREQUEST])->toBe('POST');
    expect($wire->requests[0][CURLOPT_URL])->toBe('https://fm.example.test/fmi/data/v2/databases/Test%20File/sessions');
    expect($wire->requests[0][CURLOPT_POSTFIELDS])->toBe('{}');
    expect($wire->requests[1][CURLOPT_CUSTOMREQUEST])->toBe('DELETE');
    expect($wire->requests[1][CURLOPT_URL])->toEndWith('/Test%20File/sessions/test-session-token');
    expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('test-session-token', 'private-api-user', 'private-api-password');
});

it('does not reuse a test session across database files', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('first-session-token'), dataApiProtocolReply(), dataApiProtocolReply('second-session-token'), dataApiProtocolReply()]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);

    connectionWorkflowTest($workflow, $saved['id'], database: 'First');
    connectionWorkflowTest($workflow, $saved['id'], database: 'Second');

    expect($wire->requests)->toHaveCount(4);
    expect($wire->requests[0][CURLOPT_URL])->toEndWith('/First/sessions');
    expect($wire->requests[2][CURLOPT_URL])->toEndWith('/Second/sessions');
});

it('rejects stale and disabled connections before authentication', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);

    connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'enabled' => '0', 'secret_action' => 'keep', 'username' => '', 'password' => '']);

    expect(fn() => connectionWorkflowTest($workflow, $saved['id']))->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');
    expect(fn() => connectionWorkflowTest($workflow, $saved['id'], 2))->toThrow(ContractViolation::class, 'CONNECTION_UNAVAILABLE');
    expect($wire->requests)->toBe([]);
});

it('does not retry rejected authentication', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply(status: 401, code: '212')]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);

    expect(fn() => connectionWorkflowTest($workflow, $saved['id']))->toThrow(RuntimeException::class, 'CONNECTION_AUTHENTICATION_FAILED');
    expect($wire->requests)->toHaveCount(1);
});

it('reports unconfirmed logout separately from successful authentication', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('test-session-token'), dataApiProtocolReply(status: 500, code: '500')]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);
    $result = connectionWorkflowTest($workflow, $saved['id']);

    expect($result['authenticated'])->toBeTrue();
    expect($result['logout_confirmed'])->toBeFalse();
    expect($wire->requests)->toHaveCount(2);
});

it('rejects conflicting login tokens and still attempts cleanup', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $login = dataApiProtocolReply('body-session-token');
    $login['headers']['X-FM-Data-Access-Token'] = 'header-session-token';
    $wire = new QueuedDataApiExecutor([$login, dataApiProtocolReply()]);
    $workflow = connectionProbeTestWorkflow($this->store, $wire);

    expect(fn() => connectionWorkflowTest($workflow, $saved['id']))->toThrow(RuntimeException::class, 'CONNECTION_PROTOCOL_INVALID');
    expect($wire->requests)->toHaveCount(2);
});

it('requires the test-specific nonce before opening storage', function(): void {
    expect(fn() => $this->workflow->test('POST', wp_create_nonce(ConnectionAdminWorkflow::ACTION), ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'revision' => '1', 'database' => 'Test']))
        ->toThrow(RuntimeException::class, 'INVALID_NONCE');
    expect($this->factoryCalls)->toBe(0);
});

it('reuses one session across metadata calls and closes it afterward', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('reused-session-token'), dataApiProtocolReply(), dataApiProtocolReply(), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);
    $session->run(function($api): void {
        expect($api->layoutNames())->toBeInstanceOf(stdClass::class);
        expect($api->scriptNames())->toBeInstanceOf(stdClass::class);
    });

    expect($wire->requests)->toHaveCount(4);
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'GET', 'DELETE']);
    expect($wire->requests[1][CURLOPT_URL])->toEndWith('/Test%20File/layouts');
    expect($wire->requests[2][CURLOPT_URL])->toEndWith('/Test%20File/scripts');
});

it('recovers once from an expired token for a metadata read', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('expired-session-token'), dataApiProtocolReply(status: 401, code: '952'), dataApiProtocolReply('renewed-session-token'), dataApiProtocolReply(), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);
    $session->run(fn ($api) => $api->layoutNames());

    expect($wire->requests)->toHaveCount(5);
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'POST', 'GET', 'DELETE']);
    expect($wire->requests[3][CURLOPT_HTTPHEADER])->toContain('Authorization: Bearer renewed-session-token');
});

it('stops after a second invalid token instead of looping', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('first-session-token'), dataApiProtocolReply(code: '952'), dataApiProtocolReply('second-session-token'), dataApiProtocolReply(code: '952')]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => $session->run(fn ($api) => $api->layoutNames()))->toThrow(RuntimeException::class, 'CONNECTION_SESSION_EXPIRED');
    expect($wire->requests)->toHaveCount(4);
});

it('does not mistake FileMaker code 401 for HTTP unauthorized', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('valid-session-token'), dataApiProtocolReply(code: '401'), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => $session->run(fn ($api) => $api->layoutNames()))->toThrow(RuntimeException::class, 'CONNECTION_PROTOCOL_INVALID');
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
});

it('never replays a GET script after an authentication rejection', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('script-session-token'), dataApiProtocolReply(status: 401, code: '952')]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => $session->run(fn($api) => $api->requestOnce('GET', '/layouts/Main/script/DoWork')))->toThrow(RuntimeException::class, 'CONNECTION_SESSION_EXPIRED');
    expect($wire->requests)->toHaveCount(2);
});

it('returns a write failure without replaying the write', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('write-session-token'), dataApiProtocolReply(status: 500, code: '500'), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);
    $reply = $session->run(fn ($api) => $api->requestOnce('POST', '/layouts/Main/records', '{"fieldData":{}}'));

    expect($reply['status'])->toBe(500);
    expect($wire->requests)->toHaveCount(3);

    $writes = array_filter($wire->requests, static fn(array $request): bool => str_ends_with($request[CURLOPT_URL], '/records'));

    expect($writes)->toHaveCount(1);
});

it('stops using a session after the connection revision changes', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('old-revision-token'), dataApiProtocolReply(), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => $session->run(function($api) use($saved): void {
        $api->layoutNames();

        connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'enabled' => '0', 'secret_action' => 'keep', 'username' => '', 'password' => '']);

        $api->scriptNames();
    }))->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');

    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
});

it('renews an idle session before another operation', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('idle-session-token'), dataApiProtocolReply(), dataApiProtocolReply(), dataApiProtocolReply('fresh-session-token'), dataApiProtocolReply(),
        dataApiProtocolReply()]);

    $now = 100;
    $session = dataApiTestSession($this->store, $wire, $saved['id'], clock: function() use(&$now): int {
        return $now;
    });

    $session->run(function($api) use(&$now): void {
        $api->layoutNames();
        $now += 840;
        $api->scriptNames();
    });

    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE', 'POST', 'GET', 'DELETE']);
});

it('does not expose or serialize an active session token', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('private-active-session-token'), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);
    $session->run(function($api): void {
        $api->authenticate();

        ob_start();

        try {
            var_dump($api);
            $debug = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        expect($debug)->not->toContain('private-active-session-token', 'private-api-password', 'private-api-user');
        expect(fn() => serialize($api))->toThrow(RuntimeException::class, 'CONNECTION_SESSION_SERIALIZATION_FORBIDDEN');
    });

    expect($wire->requests)->toHaveCount(2);
});

it('runs the configured script once without metadata discovery', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $catalogue = sourceImportJson([sourceImportDefinition()]);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('import-session-token'), dataApiScriptReply($catalogue), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);
    $parameter = '{"scope":"A&B","name":"é"}';

    $result = (new DataApiScriptRunner())->fetch($session, 'API Forms', 'Generate Catalogue', $parameter);

    expect($result)->toBe($catalogue);
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
    expect($wire->requests[1][CURLOPT_URL])->toBe('https://fm.example.test/fmi/data/v2/databases/Test%20File/layouts/API%20Forms/script/Generate%20Catalogue?script.param='.rawurlencode($parameter));
});

it('does not replay the import script after an expired-token response', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('import-session-token'), dataApiProtocolReply(status: 401, code: '952')]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => (new DataApiScriptRunner())->fetch($session, 'API', 'Generate'))->toThrow(RuntimeException::class, 'CONNECTION_SESSION_EXPIRED');
    expect($wire->requests)->toHaveCount(2);
});

it('closes the session after an import script error', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('import-session-token'), dataApiScriptReply('{}', scriptError: '3'), dataApiProtocolReply()]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => (new DataApiScriptRunner())->fetch($session, 'API', 'Generate'))->toThrow(RuntimeException::class, 'SCRIPT_IMPORT_SCRIPT_FAILED');
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
});

it('rejects invalid script configuration before authentication', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([]);
    $session = dataApiTestSession($this->store, $wire, $saved['id']);

    expect(fn() => (new DataApiScriptRunner())->fetch($session, 'API', '../Generate'))->toThrow(InvalidArgumentException::class);
    expect($wire->requests)->toBe([]);
});

it('lists unique accessible scripts without executing them', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $reply = dataApiProtocolReply();
    $reply['body'] = json_encode([
        'response' => [
            'scripts' => [
                ['name' => 'Process contact', 'isFolder' => false],
                ['name' => 'Utilities', 'isFolder' => true, 'folderScriptNames' => [['name' => 'Notify', 'isFolder' => false], ['name' => '-', 'isFolder' => false], ['name' => 'Duplicate', 'isFolder' => false]]],
                ['name' => 'Duplicate', 'isFolder' => false]
            ],
        ],
        'messages' => [['code' => '0', 'message' => 'OK']]
    ], JSON_THROW_ON_ERROR);

    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('discovery-token'), $reply, dataApiProtocolReply()]);
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($wire));
    $discovery = new DataApiDiscovery($this->store, $transport);

    expect($discovery->scripts(get_current_blog_id(), $saved['id'], $saved['revision'], 'Test File'))->toBe(['Process contact', 'Notify']);
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
    expect($wire->requests[1][CURLOPT_URL])->toEndWith('/Test%20File/scripts');
});

it('creates a record once and sends the selected script parameter in the body', function(string $mode, string $payload, string $scriptError, string $expectedStatus): void {
    $saved = connectionWorkflowSave($this->workflow);
    $reply = dataApiProtocolReply();
    $reply['body'] = json_encode(['response' => ['recordId' => '123', 'scriptError' => $scriptError], 'messages' => [['code' => '0', 'message' => 'OK']]], JSON_THROW_ON_ERROR);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('delivery-token'), $reply, dataApiProtocolReply()]);
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($wire));
    $target = new DataApiFormTarget($saved['id'], 'Test File', 'Incoming', $mode, ['email' => 'Email'], $mode === 'layout_script' ? 'Process contact' : '', $mode === 'layout_script' 
        && $payload === 'manual' ? 'Website' : '', $payload);
    $envelope = inboxTestEnvelope();
    $result = (new DataApiRecordDelivery($this->store, $transport))->send(get_current_blog_id(), $target, $saved['revision'], $envelope);

    expect($result['status'])->toBe($expectedStatus);
    expect($result['record_id'])->toBe('123');

    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'POST', 'DELETE']);
    expect($wire->requests[1][CURLOPT_URL])->toEndWith('/layouts/Incoming/records');

    $body = json_decode($wire->requests[1][CURLOPT_POSTFIELDS], true, 64, JSON_THROW_ON_ERROR);

    expect($body['fieldData'])->toBe(['Email' => 'private@example.com']);
    expect($body['dateformats'])->toBe(2);

    if ($mode === 'layout_script') {
        expect($body['script'])->toBe('Process contact');
        expect($body['script.param'])->toBe($payload === 'all_fields' ? $envelope : 'Website');

    } else {
        expect(array_key_exists('script', $body))->toBeFalse();

    }
})->with([
    'layout' => ['layout', 'manual', '0', 'delivered'],
    'fixed parameter' => ['layout_script', 'manual', '0', 'delivered'],
    'full envelope' => ['layout_script', 'all_fields', '0', 'delivered'],
    'record created but script failed' => ['layout_script', 'manual', '3', 'script_issue']
]);

it('stores OData connections with encrypted credentials and explicit protocol access', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odata']);

    expect($saved['connector'])->toBe('odata');
    expect($this->store->find(get_current_blog_id(), $saved['id']))->toBe($saved);

    $row = $this->db->rows("SELECT * FROM `{$this->table}`")[0];

    expect($row['secret_box'])->toStartWith('fmcred1.');
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('private-api-user', 'private-api-password');

    expect(fn() => $this->store->runtime(get_current_blog_id(), $saved['id'], 1))->toThrow(ContractViolation::class, 'CONNECTION_CONNECTOR_MISMATCH');

    $runtime = $this->store->runtime(get_current_blog_id(), $saved['id'], 1, 'odata');

    expect($runtime['username'])->toBe('private-api-user');
    expect($runtime['password'])->toBe(' private-api-password ');
});

it('changes an unused connector only with deliberate credential review', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $before = $this->db->rows("SELECT * FROM `{$this->table}`");

    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odata', 'secret_action' => 'keep', 'username' => '', 'password' => '']))
        ->toThrow(ContractViolation::class, 'CONNECTION_CREDENTIAL_REVIEW_REQUIRED');
    expect($this->db->rows("SELECT * FROM `{$this->table}`"))->toBe($before);

    $changed = connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odata']);

    expect($changed['connector'])->toBe('odata');
    expect($changed['revision'])->toBe(2);

    $returned = connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '2', 'connector' => 'data_api']);

    expect($returned['connector'])->toBe('data_api');
    expect($returned['revision'])->toBe(3);
});

it('preserves the connector when an internal caller omits it', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odata']);
    $updated = $this->store->save(get_current_blog_id(), $saved['id'], 1, 'Renamed OData connection', $saved['base_url'], true, 'keep');

    expect($updated['connector'])->toBe('odata');
    expect($updated['revision'])->toBe(2);
});

it('blocks connector changes while retained imports or targets reference it', function(string $kind): void {
    $saved = connectionWorkflowSave($this->workflow);
    $dependencyTable = connectionDependencyFixture($this->db, $this->prefix, $kind, $saved['id']);
    $before = $this->db->rows("SELECT * FROM `{$this->table}`");

    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odata']))->toThrow(ContractViolation::class, 'CONNECTION_TYPE_IN_USE');
    expect($this->db->rows("SELECT * FROM `{$this->table}`"))->toBe($before);

    // Ordinary edits remain available without changing the connector.
    $renamed = connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'name' => 'Renamed linked connection', 'secret_action' => 'keep', 'username' => '', 'password' => '']);

    expect($renamed['revision'])->toBe(2);
    expect($renamed['connector'])->toBe('data_api');

    // The source fixture has no forms: its saved configuration still blocked.
    $this->db->run("DELETE FROM `{$dependencyTable}`");

    $changed = connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '2', 'connector' => 'odata']);

    expect($changed['connector'])->toBe('odata');
    expect($changed['revision'])->toBe(3);
})->with(['assistant', 'script', 'target']);

it('does not confuse another connections dependencies with this connection', function(): void {
    $first = connectionWorkflowSave($this->workflow);
    $second = connectionWorkflowSave($this->workflow, ['name' => 'Another connection']);

    connectionDependencyFixture($this->db, $this->prefix, 'script', $second['id']);

    $changed = connectionWorkflowSave($this->workflow, ['id' => $first['id'], 'revision' => '1', 'connector' => 'odata']);

    expect($changed['connector'])->toBe('odata');
    expect($this->store->find(get_current_blog_id(), $second['id'])['connector'])->toBe('data_api');
});

it('blocks type changes when dependency configuration cannot be interpreted', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $table = connectionDependencyFixture($this->db, $this->prefix, 'script', $saved['id']);

    $this->db->run($this->db->sql("UPDATE `{$table}` SET configuration_json=%s", '{'));

    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odata']))->toThrow(ContractViolation::class, 'CONNECTION_TYPE_IN_USE');
    expect($this->store->find(get_current_blog_id(), $saved['id'])['revision'])->toBe(1);
});

it('rejects unknown connector types without saving', function(): void {
    expect(fn() => connectionWorkflowSave($this->workflow, ['connector' => 'unsupported']))->toThrow(InvalidArgumentException::class);
    expect($this->store->page(get_current_blog_id())['items'])->toBe([]);
});

it('tests a named OData connection with one read and no script or session requests', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odata']);
    $wire = new QueuedDataApiExecutor([['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"value":[{"name":"Incoming","kind":"EntitySet","url":"Incoming"}]}']]);
    $discovery = new ODataDiscovery($this->store, new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($wire), protocol: 'odata')));
    $workflow = new ConnectionAdminWorkflow(fn(): ConnectionStore => $this->store, fn(ConnectionStore $store): ConnectionProbe => new ConnectionProbe($store, odata: $discovery));
    $result = connectionWorkflowTest($workflow, $saved['id'], database: 'Test File');

    expect($result['authenticated'])->toBeTrue();
    expect($wire->requests)->toHaveCount(1);
    expect($wire->requests[0][CURLOPT_CUSTOMREQUEST])->toBe('GET');
    expect($wire->requests[0][CURLOPT_URL])->toBe('https://fm.example.test/fmi/odata/v4/Test%20File');
    expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('private-api-user', 'private-api-password');
});

it('rejects named OData discovery through a Data API connection before transmission', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $wire = new QueuedDataApiExecutor([]);
    $discovery = new ODataDiscovery($this->store, new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($wire),
        protocol: 'odata')));

    expect(fn() => $discovery->files(get_current_blog_id(), $saved['id'], 1))->toThrow(ContractViolation::class, 'CONNECTION_CONNECTOR_MISMATCH');
    expect($wire->requests)->toBe([]);
});

it('discards discovery results when the connection changes during the request', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odata']);
    $wire = new QueuedDataApiExecutor([['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"value":[{"name":"Test File","url":"Test File"}]}']]);
    $executor = function(array $options) use ($wire, $saved): array {
        $reply = $wire($options);

        connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odata', 'name' => 'Changed during discovery', 'secret_action' => 'keep', 'username' => '',
            'password' => '']);

        return $reply;
    };

    $discovery = new ODataDiscovery($this->store,new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], $executor, protocol: 'odata')));

    expect(fn() => $discovery->files(get_current_blog_id(), $saved['id'], 1))->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');
    expect($wire->requests)->toHaveCount(1);
});

it('saves ODBC settings from the connection workflow without deployment configuration', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odbc', 'base_url' => '', 'dsn' => 'FM Test', 'database' => 'Test File']);
    $settings = OdbcSettings::fromJson($saved['base_url']);

    expect($settings->dsn)->toBe('FM Test');
    expect($settings->database)->toBe('Test File');
    expect($this->workflow->find($saved['id']))->toBe($saved);

    $runtime = $this->store->runtime(get_current_blog_id(), $saved['id'], 1, 'odbc');

    expect(OdbcSettings::fromJson($runtime['base_url'])->dsn)->toBe('FM Test');
    expect($runtime['username'])->toBe('private-api-user');
    expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'],
        'revision' => '1',
        'connector' => 'odbc',
        'base_url' => '',
        'dsn' => 'Another DSN',
        'database' => 'Test File',
        'secret_action' => 'keep',
        'username' => '',
        'password' => '',
    ]))->toThrow(ContractViolation::class, 'CONNECTION_CREDENTIAL_REVIEW_REQUIRED');
});

it('keeps an existing profile connection visible for reconfiguration', function(): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => 'odbc', 'base_url' => '', 'dsn' => 'FM_Test', 'database' => 'Test File']);

    $this->db->run($this->db->sql("UPDATE `{$this->table}` SET base_url=%s WHERE id=%s", 'odbc://old-profile', $saved['id']));

    expect($this->workflow->find($saved['id'])['id'])->toBe($saved['id']);
    expect(fn() => $this->store->runtime(get_current_blog_id(), $saved['id'], 1, 'odbc'))->toThrow(ContractViolation::class, 'ODBC_SETTINGS_REQUIRED');

    $updated = connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'connector' => 'odbc', 'base_url' => '', 'dsn' => 'FM_Test', 'database' => 'Test File']);

    expect($updated['id'])->toBe($saved['id']);
    expect($updated['revision'])->toBe(2);
    expect(OdbcSettings::fromJson($updated['base_url'])->dsn)->toBe('FM_Test');
});

it('saves network settings atomically and retains them for legacy callers', function(): void {
    $first = connectionWorkflowSave($this->workflow, ['network_addresses' => "192.168.10.20\n192.168.10.20\nfc00:0:0:0:0:0:0:1"]);

    expect($first['network_addresses'])->toBe(['192.168.10.20', 'fc00::1']);
    expect($this->workflow->find($first['id']))->toBe($first);

    $changes = ['id' => $first['id'], 'revision' => '1', 'secret_action' => 'keep', 'username' => '', 'password' => ''];
    $second = connectionWorkflowSave($this->workflow, $changes);

    expect($second['network_addresses'])->toBe($first['network_addresses']);
    expect($second['revision'])->toBe(2);

    $third = connectionWorkflowSave($this->workflow, array_replace($changes, ['revision' => '2', 'network_addresses' => '']));

    expect($third['network_addresses'])->toBe([]);
    expect($third['revision'])->toBe(3);
    expect($third['has_credentials'])->toBeTrue();
    expect($this->httpCalls)->toBe(0);
});

it('does not change a connection when its network settings are invalid', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $before = $this->db->rows("SELECT * FROM `{$this->table}`");

    foreach (['127.0.0.1', '169.254.169.254', 'not-an-ip', implode("\n", array_fill(0, 17, '192.168.10.20'))] as $addresses) {
        expect(fn() => connectionWorkflowSave($this->workflow, ['id' => $saved['id'], 'revision' => '1', 'network_addresses' => $addresses]))->toThrow(InvalidArgumentException::class);
        expect($this->db->rows("SELECT * FROM `{$this->table}`"))->toBe($before);
    }
});

it('upgrades existing connection rows without changing encrypted credentials', function(): void {
    $saved = connectionWorkflowSave($this->workflow);
    $secret = $this->db->scalar("SELECT secret_box FROM `{$this->table}`");

    $this->db->run("ALTER TABLE `{$this->table}` DROP COLUMN network_addresses");

    ConnectionSchema::install($this->db, $this->prefix);

    expect($this->workflow->find($saved['id']))->toBe($saved);
    expect($this->db->scalar("SELECT secret_box FROM `{$this->table}`"))->toBe($secret);
});

it('uses saved network access for both HTTP transports and rejects a changed DNS answer before transmission', function(string $connector): void {
    $saved = connectionWorkflowSave($this->workflow, ['connector' => $connector, 'base_url' => 'https://fm.example.test:8443', 'network_addresses' => '192.168.10.20']);
    $wire = new RecordingDataApiExecutor();
    $wire->ip = '192.168.10.20';
    $policy = ConnectionNetworkPolicy::fromDeployment($this->store);
    $path = $connector === 'odata' ? '/fmi/odata/v4/Test' : '/fmi/data/v2/databases/Test/layouts';
    $transport = new DataApiTransport($policy, static fn(string $host): array => ['192.168.10.20'], Closure::fromCallable($wire), protocol: $connector);

    expect($transport->request($saved['id'], $saved['base_url'], 'GET', $path, 'Basic dTpw')['status'])->toBe(200);
    expect($wire->options[CURLOPT_CONNECT_TO])->toBe(['fm.example.test:8443:192.168.10.20:8443']);
    expect($wire->calls)->toBe(1);

    $blocked = new DataApiTransport($policy, static fn(string $host): array => ['192.168.10.21'], Closure::fromCallable($wire), protocol: $connector);

    expect(fn() => $blocked->request($saved['id'], $saved['base_url'], 'GET', $path, 'Basic dTpw'))->toThrow(RuntimeException::class, 'CONNECTION_NETWORK_DENIED');

    expect($wire->calls)->toBe(1);
})->with(['data_api', 'odata']);