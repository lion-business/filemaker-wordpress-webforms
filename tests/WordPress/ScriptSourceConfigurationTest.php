<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;
use FileMakerForms\Catalogue\ScriptSourceStore;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Contracts\ContractViolation;

beforeEach(function(): void {
    $this->oldUser = get_current_user_id();
    $GLOBALS['fm_access_test_users'] = [];
    wp_set_current_user(wordpressAccessUser('administrator'));

    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $this->catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $this->store = new ScriptSourceStore($this->db, $this->tables);

    $this->connection = (new ConnectionStore($this->db, $this->tables->prefix))->save(get_current_blog_id(), null, 0, 'Draft connection', 'https://fm.example.test', false, 'clear');
    $this->factoryCalls = 0;
    $this->workflow = new ScriptSourceAdminWorkflow(function(): ScriptSourceStore {
        $this->factoryCalls++;

        return $this->store;
    });
});

afterEach(function(): void {
    if (isset($this->db, $this->tables)) {
        foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
            $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        }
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

it('saves a script source without importing forms', function(): void {
    $saved = scriptSourceWorkflowSave($this->workflow, $this->connection['id']);

    expect($saved['generation'])->toBe(1);
    expect($saved['definition']->database)->toBe('Forms');
    expect($this->workflow->find($saved['id']))->toEqual($saved);
    expect($this->workflow->page()['items'])->toHaveCount(1);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($this->catalogue->source($saved['id'])['method'])->toBe('script');
});

it('updates script configuration without altering historical form records', function(): void {
    $saved = scriptSourceWorkflowSave($this->workflow, $this->connection['id']);
    $form = editorProjectionRecord(state: 'active');
    $form->sourceId = $saved['id'];
    editorRestSave($this->catalogue, $form);

    $before = $this->db->rows("SELECT * FROM `{$this->tables->forms}`");
    $updated = scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['id' => $saved['id'], 'generation' => '1', 'name' => 'Renamed source', 'script' => 'Generate Updated Catalogue']);

    expect($updated['id'])->toBe($saved['id']);
    expect($updated['generation'])->toBe(2);
    expect($this->db->rows("SELECT * FROM `{$this->tables->forms}`"))->toBe($before);
});

it('rejects stale configuration changes', function(): void {
    $saved = scriptSourceWorkflowSave($this->workflow, $this->connection['id']);

    expect(fn() => scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['id' => $saved['id'], 'generation' => '0']))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($this->workflow->find($saved['id'])['generation'])->toBe(1);
});

it('does not silently replace the external source namespace', function(): void {
    $saved = scriptSourceWorkflowSave($this->workflow, $this->connection['id']);

    foreach ([['database' => 'Other File'], ['connection_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'], ['format' => 'legacy', 'legacy_locale' => 'fr_FR']] as $changes) {
        expect(fn() => scriptSourceWorkflowSave($this->workflow, $this->connection['id'], array_replace(['id' => $saved['id'], 'generation' => '1'], $changes)))
            ->toThrow(ContractViolation::class, 'SCRIPT_SOURCE_NAMESPACE_CHANGED');
    }
    expect($this->workflow->find($saved['id'])['generation'])->toBe(1);
});

it('requires an explicit locale for legacy source output', function(): void {
    expect(fn () => scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['format' => 'legacy']))->toThrow(InvalidArgumentException::class);

    $saved = scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['format' => 'legacy', 'legacy_locale' => 'fr_FR']);
    expect($saved['definition']->format)->toBe('legacy');
    expect($saved['definition']->legacyLocale)->toBe('fr_FR');
});

it('distinguishes an omitted parameter from an explicitly empty parameter', function(): void {
    $omitted = scriptSourceWorkflowSave($this->workflow, $this->connection['id']);
    $empty = scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['parameter_set' => '1', 'parameter' => '']);

    expect($omitted['definition']->parameter)->toBeNull();
    expect($empty['definition']->parameter)->toBe('');
});

it('does not convert a manual source through the script configuration action', function(): void {
    $id = wp_generate_uuid4();
    $this->catalogue->createManualSource($id, 'Manual source');

    expect(fn() => scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['id' => $id]))->toThrow(ContractViolation::class, 'SOURCE_NOT_SCRIPT');
    expect($this->catalogue->source($id)['method'])->toBe('manual');
});

it('denies unauthorized mutations before opening storage', function(): void {
    foreach ([0, wordpressAccessUser('editor')] as $userId) {
        wp_set_current_user($userId);

        expect(fn() => scriptSourceWorkflowSave($this->workflow, $this->connection['id']))->toThrow(RuntimeException::class);
    }

    expect($this->factoryCalls)->toBe(0);
});

it('adds the configuration column without changing existing source data', function(): void {
    $id = wp_generate_uuid4();
    $this->catalogue->createManualSource($id, 'Existing source');

    $before = $this->db->rows("SELECT * FROM `{$this->tables->sources}`");

    $this->db->run("ALTER TABLE `{$this->tables->sources}` DROP COLUMN configuration_json");
    
    CatalogueSchema::install($this->db, $this->tables);
    
    $after = $this->db->rows("SELECT * FROM `{$this->tables->sources}`");
    
    foreach ($before as $index => $row) {
        ksort($row, SORT_STRING);
        $before[$index] = $row;
    }
    
    foreach ($after as $index => $row) {
        ksort($row, SORT_STRING);
        $after[$index] = $row;
    }
    
    expect($after)->toBe($before);
});

it('saves and reopens an OData setup without a layout or imported forms', function(): void {
    $connections = new ConnectionStore($this->db, $this->tables->prefix);
    $connection = $connections->save(get_current_blog_id(), null, 0, 'OData imports', 'https://fm.example.test', false, 'clear', connector: 'odata');
    $saved = scriptSourceWorkflowSave($this->workflow, $connection['id'], ['layout' => '', 'script' => 'SyncForms']);
    $reopened = $this->workflow->find($saved['id']);

    expect($reopened)->toEqual($saved);
    expect($reopened['definition']->layout)->toBe('');
    expect($reopened['definition']->script)->toBe('SyncForms');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');

    expect(fn() => $connections->save(get_current_blog_id(), $connection['id'], 1, 'Changed connector', $connection['base_url'], false, 'clear', connector: 'data_api'))->toThrow(ContractViolation::class, 'CONNECTION_TYPE_IN_USE');
});

it('rolls back invalid connector specific source settings', function(): void {
    $connections = new ConnectionStore($this->db, $this->tables->prefix);
    $odata = $connections->save(get_current_blog_id(), null, 0, 'OData imports', 'https://fm.example.test', false, 'clear', connector: 'odata');

    foreach ([['layout' => 'API', 'script' => 'SyncForms'], ['layout' => '', 'script' => 'Generate Catalogue']] as $changes) {
        expect(fn() => scriptSourceWorkflowSave($this->workflow, $odata['id'], $changes))->toThrow(InvalidArgumentException::class, 'ODATA_SCRIPT_CONFIGURATION_INVALID');
    }

    expect(fn() => scriptSourceWorkflowSave($this->workflow, $this->connection['id'], ['layout' => '']))->toThrow(InvalidArgumentException::class, 'SCRIPT_SOURCE_LAYOUT_REQUIRED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->sources}`"))->toBe('0');
});