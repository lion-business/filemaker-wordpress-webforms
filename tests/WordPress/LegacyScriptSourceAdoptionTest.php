<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalDefinitionJson;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\LegacyCatalogueAdapter;
use FileMakerForms\Catalogue\LegacyScriptSourceAdoption;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceDefinition;
use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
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

    $this->connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $this->connection = $this->connections->save(get_current_blog_id(), null, 0, 'Existing FileMaker', 'https://fm.example.test', true, 'replace', 'api', 'test-password');
    $this->catalogue = new WordPressCatalogueStore($this->db, $this->tables);
    $this->sourceId = wp_generate_uuid4();
    $this->catalogue->createSource($this->sourceId, 'Existing legacy source', 'fr_FR');

    $converted = (new LegacyCatalogueAdapter())->convert(legacyTestRows(), 'fr_FR');

    (new SourceCatalogueImporter($this->catalogue, static fn(): string => wp_generate_uuid4()))->import($this->sourceId, 0, $converted['json'], function() use($converted): void {
        foreach ($converted['bindings'] as $binding) {
            $this->catalogue->bindLegacy($this->sourceId, $binding['legacy_id'], $binding['key'], CanonicalDefinitionJson::encode($binding['mapping']));
        }
    });

    $this->definition = new ScriptSourceDefinition($this->connection['id'], 'Forms', 'API_WebForms_Sync', 'API - Forms - Sync', null, 'legacy', 'fr_FR');
    $this->adoption = new LegacyScriptSourceAdoption($this->db, $this->tables);
    $this->adopt = fn(): array => $this->adoption->adopt(get_current_blog_id(), $this->sourceId, 1, 1, $this->definition);
});

afterEach(function(): void {
    if (isset($this->imports)) {
        $this->imports->discard('POST', wp_create_nonce(ScriptImportWorkflow::DISCARD_ACTION));
    }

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

it('preserves source identity, form records and numeric block bindings', function(): void {
    $forms = $this->db->rows("SELECT * FROM `{$this->tables->forms}`");
    $bindings = $this->db->rows("SELECT * FROM `{$this->tables->legacyMap}`");
    $saved = ($this->adopt)();

    expect($saved['id'])->toBe($this->sourceId);
    expect($saved['name'])->toBe('Existing legacy source');
    expect($saved['generation'])->toBe(2);
    expect($saved['definition']->format)->toBe('legacy');

    expect($this->db->rows("SELECT * FROM `{$this->tables->forms}`"))->toBe($forms);
    expect($this->db->rows("SELECT * FROM `{$this->tables->legacyMap}`"))->toBe($bindings);

    $raw = $this->db->scalar($this->db->sql("SELECT import_mapping_json FROM `{$this->tables->sources}` WHERE id = %s", $this->sourceId));
    $mappings = json_decode((string) $raw, false, 32, JSON_THROW_ON_ERROR);

    expect($mappings->form_76->external_id)->toBe('76');
    expect($mappings->form_76->fields[0]->legacy_key)->toBe('399');
    expect($bindings[0]['legacy_id'])->toBe('42');
});

it('uses the same form UUID during the first subsequent script import', function(): void {
    ($this->adopt)();

    $before = $this->db->rows("SELECT * FROM `{$this->tables->forms}`");
    $fetches = 0;
    $legacy = json_decode(legacyTestRows()[0]['schema_json'], false, 32, JSON_THROW_ON_ERROR);

    $this->imports = new ScriptImportWorkflow($this->db, $this->tables, str_repeat('k', 32), static function() use(&$fetches, $legacy): string {
        $fetches++;

        return json_encode([$legacy], JSON_THROW_ON_ERROR);
    }, actor: static fn(): string => hash('sha256', 'adoption-test-session'));

    $preview = scriptImportPreview($this->imports, $this->sourceId, 2);
    $counts = scriptImportApply($this->imports, $this->sourceId, $preview['token']);

    expect($fetches)->toBe(1);
    expect($counts['unchanged'])->toBe(1);
    expect($counts['added'])->toBe(0);
    expect($counts['generation'])->toBe(3);

    expect($this->db->rows("SELECT * FROM `{$this->tables->forms}`"))->toBe($before);
});

it('rejects a stale source generation', function(): void {
    expect(fn() => $this->adoption->adopt(get_current_blog_id(), $this->sourceId, 2, 1, $this->definition))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($this->catalogue->source($this->sourceId)['format'])->toBe('legacy_cache');
});

it('rejects a changed connection revision without adopting the source', function(): void {
    $this->connections->save(get_current_blog_id(), $this->connection['id'], 1, 'Rotated connection', 'https://fm.example.test', true, 'keep');

    expect($this->adopt)->toThrow(ContractViolation::class, 'CONNECTION_CHANGED');
    expect($this->catalogue->source($this->sourceId)['format'])->toBe('legacy_cache');
});

it('requires the previously selected legacy locale', function(): void {
    $this->definition->legacyLocale = 'en_US';

    expect($this->adopt)->toThrow(ContractViolation::class, 'LEGACY_SOURCE_LOCALE_CHANGED');
});

it('does not reinterpret legacy definitions as canonical output', function(): void {
    $this->definition->format = 'canonical';
    $this->definition->legacyLocale = null;

    expect($this->adopt)->toThrow(ContractViolation::class, 'LEGACY_SOURCE_FORMAT_REQUIRED');
});

it('requires every existing form to retain its numeric bridge', function(): void {
    $this->db->run("DELETE FROM `{$this->tables->legacyMap}`");

    expect($this->adopt)->toThrow(ContractViolation::class, 'LEGACY_BRIDGE_INCOMPLETE');
    expect($this->catalogue->source($this->sourceId)['format'])->toBe('legacy_cache');
});

it('rejects malformed private mappings without changing source metadata', function(): void {
    $before = $this->db->rows("SELECT * FROM `{$this->tables->sources}`");

    $this->db->run($this->db->sql("UPDATE `{$this->tables->legacyMap}` SET mapping_json = %s", '{}'));

    expect($this->adopt)->toThrow(ContractViolation::class, 'LEGACY_MAPPING_INVALID');
    expect($this->db->rows("SELECT * FROM `{$this->tables->sources}`"))->toBe($before);
});

it('cannot adopt the same source twice', function(): void {
    ($this->adopt)();

    expect(fn() => $this->adoption->adopt(get_current_blog_id(), $this->sourceId, 2, 1, $this->definition))->toThrow(ContractViolation::class, 'LEGACY_SOURCE_NOT_ADOPTABLE');
});