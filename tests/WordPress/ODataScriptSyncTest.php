<?php

declare(strict_types=1);

use FileMakerForms\Admin\ScriptSourcesPage;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ScriptCatalogueFetcher;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;
use FileMakerForms\Catalogue\ScriptSourceDefinition;
use FileMakerForms\Catalogue\ScriptSourceStore;
use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Connections\ODataClient;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\DataApiFormTarget;
use FileMakerForms\Submission\DataApiFormTargetStore;

beforeEach(function(): void {
    require_once ABSPATH.'wp-admin/includes/template.php';

    $this->oldUser = get_current_user_id();
    $this->oldGet = $_GET;
    $this->oldPost = $_POST;
    $this->oldServer = $_SERVER;
    $this->oldFiles = $_FILES;

    $GLOBALS['fm_access_test_users'] = [];
    wp_set_current_user(wordpressAccessUser('administrator'));

    $_GET = [];
    $_POST = [];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';

    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $this->targets = new DataApiFormTargetStore($this->db, $this->tables);
    $this->targets->install();

    $this->connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->connection = $this->connections->save(get_current_blog_id(), null, 0, 'OData catalogue', 'https://fm.example.test', true, 'replace', 'sync-user', 'sync-password', 'odata');
    $this->sources = new ScriptSourceStore($this->db, $this->tables);
    $this->sourceWorkflow = new ScriptSourceAdminWorkflow(fn(): ScriptSourceStore => $this->sources);
    $this->source = scriptSourceWorkflowSave($this->sourceWorkflow, $this->connection['id'], ['layout' => '', 'script' => 'SyncForms']);

    $this->wire = new QueuedDataApiExecutor([]);
    $this->client = new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($this->wire), protocol: 'odata'));
    $this->fetcher = new ScriptCatalogueFetcher($this->connections, odata: $this->client);
    $this->workflow = new ScriptImportWorkflow($this->db, $this->tables, str_repeat('s', 32), fn(ScriptSourceDefinition $definition, int $revision): string => $this->fetcher->fetch(get_current_blog_id(), $definition, $revision));

    $this->pageFactory = fn(): ScriptSourcesPage => new ScriptSourcesPage(fn(): array => ['configuration' => $this->sourceWorkflow, 'imports' => $this->workflow, 'db' => $this->db, 'tables' => $this->tables],
        static function(string $url): never {
            throw new RuntimeException('TEST_SCRIPT_SETUP_REDIRECT');
        }
    );
});

afterEach(function(): void {
    foreach ([$this->targets->table(), $this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    wp_set_current_user(0);
    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);

    $_GET = $this->oldGet;
    $_POST = $this->oldPost;
    $_SERVER = $this->oldServer;
    $_FILES = $this->oldFiles;

    $this->db->close();
});

it('syncs a named OData script once without layout discovery or API sessions', function(): void {
    $json = sourceImportJson([sourceImportDefinition()]);
    $this->wire->replies = [odataCatalogueReply($json)];

    $counts = scriptImportSync($this->workflow, $this->source['id']);

    expect($counts['added'])->toBe(1);
    expect($counts['generation'])->toBe(2);
    expect($this->wire->requests)->toHaveCount(1);

    $request = $this->wire->requests[0];

    expect($request[CURLOPT_CUSTOMREQUEST])->toBe('POST');
    expect($request[CURLOPT_URL])->toBe('https://fm.example.test/fmi/odata/v4/Forms/Script.SyncForms');
    expect($request[CURLOPT_POSTFIELDS])->toBe('');

    $reopened = $this->sources->find($this->source['id']);

    expect($reopened['definition']->layout)->toBe('');
    expect($reopened['generation'])->toBe(2);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('1');
});

it('preserves identity activation targets and omitted forms across OData syncs', function(): void {
    $this->wire->replies = [
        odataCatalogueReply(sourceImportJson([sourceImportDefinition(), sourceImportDefinition('omitted')])),
        odataCatalogueReply(sourceImportJson([sourceImportDefinition('contact', 2, 'Updated contact')])),
        odataCatalogueReply(sourceImportJson([sourceImportDefinition('contact', 2, 'Updated contact')])),
        odataCatalogueReply(sourceImportJson([]))
    ];

    scriptImportSync($this->workflow, $this->source['id']);

    $this->db->run("UPDATE `{$this->tables->forms}` SET state='active'");
    $contact = $this->db->rows("SELECT * FROM `{$this->tables->forms}` WHERE form_key='contact'")[0];
    $omitted = $this->db->rows("SELECT * FROM `{$this->tables->forms}` WHERE form_key='omitted'")[0];
    $destination = $this->connections->save(get_current_blog_id(), null, 0, 'Separate submission server', 'https://destination.example.test', true, 'replace', 'destination-user', 'destination-password');

    $this->targets->save(get_current_blog_id(), $contact['id'], 1, 0, 1, new DataApiFormTarget($destination['id'], 'Submissions', 'Incoming', 'layout', ['email' => 'Email']));

    $targetTable = $this->targets->table();
    $targetBefore = $this->db->rows("SELECT * FROM `{$targetTable}`");

    $changed = scriptImportSync($this->workflow, $this->source['id'], 2);

    expect($changed['updated'])->toBe(1);
    expect($changed['retired'])->toBe(0);

    $updated = $this->db->rows("SELECT * FROM `{$this->tables->forms}` WHERE form_key='contact'")[0];

    expect($updated['id'])->toBe($contact['id']);
    expect((int) $updated['revision'])->toBe(2);
    expect($updated['state'])->toBe('active');

    expect($this->db->rows("SELECT * FROM `{$this->tables->forms}` WHERE form_key='omitted'")[0])->toBe($omitted);
    expect($this->db->rows("SELECT * FROM `{$targetTable}`"))->toBe($targetBefore);

    $beforeNoOps = $this->db->rows("SELECT * FROM `{$this->tables->forms}` ORDER BY id");
    $unchanged = scriptImportSync($this->workflow, $this->source['id'], 3);
    $empty = scriptImportSync($this->workflow, $this->source['id'], 3);

    expect($unchanged['unchanged'])->toBe(1);
    expect($unchanged['generation'])->toBe(3);
    expect($empty['added'])->toBe(0);
    expect($empty['generation'])->toBe(3);

    expect($this->db->rows("SELECT * FROM `{$this->tables->forms}` ORDER BY id"))->toBe($beforeNoOps);
    expect($this->db->rows("SELECT * FROM `{$targetTable}`"))->toBe($targetBefore);
    expect($this->wire->requests)->toHaveCount(4);
});

it('rejects an invalid returned catalogue without partial imports', function(string $case): void {
    $json = match ($case) {
        'invalid_json' => '{',
        'duplicate_member' => '{"kind":"fm_forms.catalogue","schema_version":1,"forms":[],"forms":[]}',
        'duplicate_form' => sourceImportJson([sourceImportDefinition('new_form'), sourceImportDefinition('new_form')])
    };

    $this->wire->replies = [odataCatalogueReply($json)];

    expect(fn() => scriptImportSync($this->workflow, $this->source['id']))->toThrow(ContractViolation::class);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($this->sources->find($this->source['id'])['generation'])->toBe(1);
    expect($this->wire->requests)->toHaveCount(1);
})->with(['invalid_json', 'duplicate_member', 'duplicate_form']);

it('does not import or replay after an OData script failure', function(): void {
    $this->wire->replies = [odataCatalogueReply(sourceImportJson([sourceImportDefinition()]), code: 3)];

    expect(fn() => scriptImportSync($this->workflow, $this->source['id']))->toThrow(RuntimeException::class, 'ODATA_SCRIPT_FAILED');

    expect($this->wire->requests)->toHaveCount(1);
    expect($this->sources->find($this->source['id'])['generation'])->toBe(1);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('does not replay a script after an unconfirmed transport result', function(): void {
    expect(fn() => scriptImportSync($this->workflow, $this->source['id']))->toThrow(RuntimeException::class, 'CONNECTION_TRANSPORT_FAILED');

    expect($this->wire->requests)->toHaveCount(1);
    expect($this->sources->find($this->source['id'])['generation'])->toBe(1);
});

it('rejects output when credentials or source settings change during execution', function(string $change): void {
    $this->wire->replies = [odataCatalogueReply(sourceImportJson([sourceImportDefinition()]))];

    $executor = function(array $options) use ($change): array {
        $reply = ($this->wire)($options);

        if ($change === 'connection') {
            $this->connections->save(get_current_blog_id(), $this->connection['id'], 1, 'Rotated connection', $this->connection['base_url'], true, 'replace', 'sync-user', 'rotated-password', 'odata');
        } else {
            scriptSourceWorkflowSave($this->sourceWorkflow, $this->connection['id'], ['id' => $this->source['id'], 'generation' => '1', 'layout' => '', 'script' => 'AnotherSync']);
        }

        return $reply;
    };

    $this->fetcher = new ScriptCatalogueFetcher($this->connections, odata: new ODataClient(new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'],
            $executor, protocol: 'odata')));

    expect(fn() => scriptImportSync($this->workflow, $this->source['id']))->toThrow(ContractViolation::class, $change === 'connection' ? 'CONNECTION_CHANGED' : 'SOURCE_CHANGED');

    expect($this->wire->requests)->toHaveCount(1);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
})->with(['connection', 'source']);

it('keeps Data API catalogue fetching on its existing session protocol', function(): void {
    $connection = $this->connections->save(get_current_blog_id(), null, 0, 'Data API imports', 'https://fm.example.test', true, 'replace', 'api-user', 'api-password');
    $json = sourceImportJson([sourceImportDefinition()]);
    $wire = new QueuedDataApiExecutor([dataApiProtocolReply('catalogue-session-token'), dataApiScriptReply($json), dataApiProtocolReply()]);
    $fetcher = new ScriptCatalogueFetcher($this->connections, dataApi: new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($wire)),
        odata: $this->client);

    $result = $fetcher->fetch(get_current_blog_id(), new ScriptSourceDefinition($connection['id'], 'Forms', 'API', 'Generate Catalogue', null, 'canonical', null), 1);

    expect($result)->toBe($json);
    expect(array_column($wire->requests, CURLOPT_CUSTOMREQUEST))->toBe(['POST', 'GET', 'DELETE']);
    expect($this->wire->requests)->toBe([]);
});

it('reopens an OData script setup without a layout control', function(): void {
    $_GET = ['source' => $this->source['id']];

    ob_start();

    try {
        ($this->pageFactory)()->render();
        $html = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect(fieldRenderNodes($html, '//input[@name="script" and @value="SyncForms"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@name="layout"]')->length)->toBe(0);

    expect($html)->not->toContain('sync-user', 'sync-password');
    expect($this->wire->requests)->toBe([]);
});

it('offers OData for both script sync and Assistant setup', function(): void {
    $api = $this->connections->save(get_current_blog_id(), null, 0, 'Data API Assistant', 'https://fm.example.test', false, 'clear');

    ob_start();

    try {
        ($this->pageFactory)()->render();
        $html = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect(fieldRenderNodes($html, '//select[@id="fm_source_connection_id"]/option[@value="'.$this->connection['id'].'"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@id="fm_assistant_connection"]/option[@value="'.$this->connection['id'].'"]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//select[@id="fm_assistant_connection"]/option[@value="'.$api['id'].'"]')->length)->toBe(1);

    expect($this->wire->requests)->toBe([]);
});

it('saves an OData setup from the page when no layout field is submitted', function(): void {
    $input = scriptSourceTestInput(['name' => 'Created from the page', 'connection_id' => $this->connection['id'], 'script' => 'SyncForms']);

    unset($input['layout']);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = wp_slash(array_replace($input, ['fm_intent' => 'save', '_wpnonce' => wp_create_nonce(ScriptSourceAdminWorkflow::ACTION)]));

    expect(fn() => ($this->pageFactory)()->prepare())->toThrow(RuntimeException::class, 'TEST_SCRIPT_SETUP_REDIRECT');

    $sources = $this->sources->page()['items'];

    expect($sources)->toHaveCount(2);

    $created = array_values(array_filter($sources, static fn(array $source): bool => $source['name'] === 'Created from the page'));

    expect($created)->toHaveCount(1);
    expect($created[0]['definition']->layout)->toBe('');
    expect($this->wire->requests)->toBe([]);
});