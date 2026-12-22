<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;
use FileMakerForms\Catalogue\ScriptSourceDefinition;
use FileMakerForms\Catalogue\ScriptSourceStore;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Contracts\ContractViolation;

beforeEach(function(): void {
    $this->oldUser = get_current_user_id();
    $GLOBALS['fm_access_test_users'] = [];
    $this->admin = wordpressAccessUser('administrator');
    wp_set_current_user($this->admin);

    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();
    CatalogueSchema::install($this->db, $this->tables);
    ConnectionSchema::install($this->db, $this->tables->prefix);

    $this->connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->connection = $this->connections->save(get_current_blog_id(), null, 0, 'Import connection', 'https://fm.example.test', true, 'replace', 'api', 'test-password');
    $this->sources = new ScriptSourceStore($this->db, $this->tables);
    $this->sourceWorkflow = new ScriptSourceAdminWorkflow(fn(): ScriptSourceStore => $this->sources);
    $this->source = scriptSourceWorkflowSave($this->sourceWorkflow, $this->connection['id']);
    $this->raw = sourceImportJson([sourceImportDefinition()]);
    $this->fetches = 0;
    $this->now = 1800000000;
    $this->actor = 'session-a';

    $this->workflow = new ScriptImportWorkflow($this->db, $this->tables, str_repeat('k', 32), function(ScriptSourceDefinition $definition, int $revision): string {
        $this->fetches++;

        return $this->raw;
    }, fn(): int => $this->now, fn(): string => hash('sha256', get_current_user_id().'|'.$this->actor));
});

afterEach(function(): void {
    wp_set_current_user($this->admin);
    $this->actor = 'session-a';
    $this->workflow->discard('POST', wp_create_nonce(ScriptImportWorkflow::DISCARD_ACTION));

    foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources, ConnectionSchema::table($this->tables->prefix)] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }

    wp_set_current_user(0);
    require_once ABSPATH.'wp-admin/includes/user.php';

    foreach ($GLOBALS['fm_access_test_users'] as $id) {
        wp_delete_user($id);
    }

    wp_set_current_user($this->oldUser);
    $this->db->close();
});

it('previews once and applies the retained catalogue without fetching again', function(): void {
    $preview = scriptImportPreview($this->workflow, $this->source['id']);

    expect($preview['counts']['added'])->toBe(1);
    expect($this->fetches)->toBe(1);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($this->workflow->review($this->source['id']))->toEqual($preview);
    expect($this->fetches)->toBe(1);

    $counts = scriptImportApply($this->workflow, $this->source['id'], $preview['token']);
    expect($counts['added'])->toBe(1);
    expect($counts['generation'])->toBe(2);
    expect($this->fetches)->toBe(1);

    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');
});

it('preserves form UUIDs when the same catalogue is imported again', function(): void {
    $first = scriptImportPreview($this->workflow, $this->source['id']);
    scriptImportApply($this->workflow, $this->source['id'], $first['token']);

    $id = $this->db->scalar("SELECT id FROM `{$this->tables->forms}`");
    $second = scriptImportPreview($this->workflow, $this->source['id'], 2);
    $counts = scriptImportApply($this->workflow, $this->source['id'], $second['token']);

    expect($counts['unchanged'])->toBe(1);
    expect($this->fetches)->toBe(2);
    expect($this->db->scalar("SELECT id FROM `{$this->tables->forms}`"))->toBe($id);
});

it('rejects a preview after source configuration changes', function(): void {
    $preview = scriptImportPreview($this->workflow, $this->source['id']);

    scriptSourceWorkflowSave($this->sourceWorkflow, $this->connection['id'], ['id' => $this->source['id'], 'generation' => '1', 'script' => 'Other Generator']);

    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($this->fetches)->toBe(1);
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('rejects a preview after credential rotation', function(): void {
    $preview = scriptImportPreview($this->workflow, $this->source['id']);

    $this->connections->save(get_current_blog_id(), $this->connection['id'], 1, 'Import connection', 'https://fm.example.test', true, 'replace', 'api', 'rotated-password');

    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');
    expect($this->fetches)->toBe(1);
});

it('binds the preview to the administrator session and expiry', function(): void {
    $preview = scriptImportPreview($this->workflow, $this->source['id']);

    $this->actor = 'session-b';

    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');

    $this->actor = 'session-a';
    $this->now += 900;

    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');
});

it('invalidates the previous snapshot when a new preview fails', function(): void {
    $preview = scriptImportPreview($this->workflow, $this->source['id']);
    $this->raw = '{';

    expect(fn() => scriptImportPreview($this->workflow, $this->source['id']))->toThrow(ContractViolation::class, 'JSON_INVALID');
    expect(fn() => scriptImportApply($this->workflow, $this->source['id'], $preview['token']))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');
    expect($this->sources->find($this->source['id'])['generation'])->toBe(1);
});

it('normalizes legacy output and commits private mappings without local IDs', function(): void {
    $source = scriptSourceWorkflowSave($this->sourceWorkflow, $this->connection['id'], ['format' => 'legacy', 'legacy_locale' => 'fr_FR']);
    $legacy = json_decode(legacyTestRows()[0]['schema_json'], false, 64, JSON_THROW_ON_ERROR);
    $this->raw = json_encode((object) ['forms' => [$legacy]], JSON_THROW_ON_ERROR);

    $preview = scriptImportPreview($this->workflow, $source['id']);
    scriptImportApply($this->workflow, $source['id'], $preview['token']);

    $rows = $this->db->rows($this->db->sql("SELECT form_key,definition_json FROM `{$this->tables->forms}` WHERE source_id=%s", $source['id']));

    expect($rows)->toHaveCount(1);
    expect($rows[0]['form_key'])->toBe('form_76');
    expect($rows[0]['definition_json'])->not->toContain('external_id', 'legacy_key');

    $mappingJson = $this->db->scalar($this->db->sql("SELECT import_mapping_json FROM `{$this->tables->sources}` WHERE id=%s", $source['id']));
    $mappings = json_decode($mappingJson, false, 64, JSON_THROW_ON_ERROR);

    expect($mappings->form_76->external_id)->toBe('76');
    expect($mappings->form_76->fields[0]->legacy_key)->toBe('399');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->legacyMap}`"))->toBe('0');
});

it('requires separate preview and apply nonces', function(): void {
    expect(fn() => $this->workflow->preview('POST', 'forged', $this->source['id'], 1))->toThrow(RuntimeException::class, 'INVALID_NONCE');
    expect($this->fetches)->toBe(0);

    $preview = scriptImportPreview($this->workflow, $this->source['id']);

    expect(fn() => $this->workflow->apply('POST', wp_create_nonce(ScriptImportWorkflow::PREVIEW_ACTION), $this->source['id'], $preview['token']))->toThrow(RuntimeException::class, 'INVALID_NONCE');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});