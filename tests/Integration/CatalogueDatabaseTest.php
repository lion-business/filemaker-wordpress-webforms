<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Catalogue\SourceCatalogueClearer;
use FileMakerForms\Catalogue\LegacyCacheMigration;
use FileMakerForms\Contracts\ContractViolation;

beforeEach(function(): void {
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    CatalogueSchema::install($this->db, $this->tables);

    $this->store = new WordPressCatalogueStore($this->db, $this->tables);
    $this->a = '11111111-1111-4111-8111-111111111111';
    $this->b = '22222222-2222-4222-8222-222222222222';
    $this->store->createSource($this->a, 'A', 'en_US');
    $this->store->createSource($this->b, 'B');

    $this->importer = new SourceCatalogueImporter($this->store, static fn(): string => bin2hex(random_bytes(4)).'-'.bin2hex(random_bytes(2)).'-4'.substr(bin2hex(random_bytes(2)), 1).'-8'.substr(bin2hex(random_bytes(2)), 1).'-'.bin2hex(random_bytes(6)));

    $t = $this->tables->legacy;

    $this->db->run("CREATE TABLE `{$t}` (id BIGINT UNSIGNED PRIMARY KEY, filemaker_id BIGINT UNSIGNED, form_key VARCHAR(191), version BIGINT UNSIGNED, schema_json LONGTEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    $r = legacyTestRows()[0];

    $this->db->run($this->db->sql("INSERT INTO `{$t}` (id,filemaker_id,form_key,version,schema_json) VALUES (%d,%d,%s,%d,%s)", (int) $r['id'], (int) $r['filemaker_id'], $r['form_key'], (int) $r['version'], $r['schema_json']));
});

afterEach(function(): void {
    if (!isset($this->db, $this->tables) || !str_starts_with($this->tables->prefix, 'fmwt_')) {
        return;
    }

    foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources, $this->tables->legacy] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('installs idempotently and rejects an invalid schema without repairing it silently', function(): void {
    CatalogueSchema::install($this->db, $this->tables);

    $this->db->run("ALTER TABLE `{$this->tables->forms}` DROP INDEX source_key");

    expect(fn() => CatalogueSchema::verify($this->db, $this->tables))->toThrow(RuntimeException::class, 'CATALOGUE_SCHEMA_INDEX_INVALID');
    expect(fn() => $this->importer->import($this->a, 0, sourceImportJson([sourceImportDefinition()])))->toThrow(RuntimeException::class, 'CATALOGUE_SCHEMA_INDEX_INVALID');

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('persists equal keys in separate sources and replaces only the selected source', function(): void {
    $json = sourceImportJson([sourceImportDefinition()]);

    $this->importer->import($this->a, 0, $json);
    $this->importer->import($this->b, 0, $json);

    $other = $this->db->rows($this->db->sql("SELECT * FROM `{$this->tables->forms}` WHERE source_id=%s", $this->b));

    $this->importer->import($this->a, 1, sourceImportJson([sourceImportDefinition('new_form')]));

    expect($this->db->rows($this->db->sql("SELECT * FROM `{$this->tables->forms}` WHERE source_id=%s", $this->b)))->toBe($other);
    expect($this->db->scalar($this->db->sql("SELECT present FROM `{$this->tables->forms}` WHERE source_id=%s AND form_key='contact'", $this->a)))->toBe('0');
});

it('rolls back earlier writes after a real unique-index failure', function(): void {
    $collision = 'a0000000-0000-4000-8000-000000000001';

    (new SourceCatalogueImporter($this->store, fn(): string => $collision))->import($this->b, 0, sourceImportJson([sourceImportDefinition()]));

    $n = 0;

    $importer = new SourceCatalogueImporter($this->store, function() use(&$n, $collision): string {
        return ++$n === 1 ? 'a0000000-0000-4000-8000-000000000002' : $collision;
    });

    expect(fn() => $importer->import($this->a, 0, sourceImportJson([sourceImportDefinition('one'), sourceImportDefinition('two')])))->toThrow(RuntimeException::class, 'CATALOGUE_DATABASE_FAILED');
    expect($this->db->scalar($this->db->sql("SELECT COUNT(*) FROM `{$this->tables->forms}` WHERE source_id=%s", $this->a)))->toBe('0');
    expect($this->store->source($this->a)['generation'])->toBe('0');
});

it('preserves legacy numeric IDs and applies the bridge in the same commit', function(): void {
    $before = $this->store->legacyRows();
    $migration = new LegacyCacheMigration($this->store, fn(): string => 'a0000000-0000-4000-8000-000000000001');
    $plan = $migration->preview($this->a);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');

    $result = $migration->apply($this->a, $plan['generation'], $plan['digest']);

    expect($result['added'])->toBe(1);
    expect($this->store->legacyRows())->toBe($before);
    expect($this->db->scalar("SELECT legacy_id FROM `{$this->tables->legacyMap}`"))->toBe('42');
    expect($this->db->scalar("SELECT state FROM `{$this->tables->forms}`"))->toBe('draft');

    $again = $migration->preview($this->a);

    expect($migration->apply($this->a, $again['generation'], $again['digest'])['unchanged'])->toBe(1);
});

it('rejects changed previews and stale generations without changing the bridge', function(): void {
    $migration = new LegacyCacheMigration($this->store, fn(): string => 'a0000000-0000-4000-8000-000000000001');
    $plan = $migration->preview($this->a);

    $this->db->run($this->db->sql("UPDATE `{$this->tables->sources}` SET legacy_locale=%s WHERE id=%s", 'fr_FR', $this->a));

    expect(fn() => $migration->apply($this->a, 0, $plan['digest']))->toThrow(ContractViolation::class, 'LEGACY_PREVIEW_CHANGED');

    $plan = $migration->preview($this->a);
    $migration->apply($this->a, 0, $plan['digest']);

    expect(fn() => $migration->apply($this->a, 0, $plan['digest']))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');
    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->legacyMap}`"))->toBe('1');
});

it('holds a real source row lock against a second connection', function(): void {
    $otherDb = new CatalogueConnection();
    $otherDb->run('SET SESSION innodb_lock_wait_timeout=1');

    $other = new WordPressCatalogueStore($otherDb, $this->tables);

    $this->store->transaction(function() use($other): void {
        $this->store->lockSource($this->a);

        expect(fn() => $other->transaction(fn() => $other->lockSource($this->a)))->toThrow(RuntimeException::class, 'CATALOGUE_DATABASE_FAILED');
    });
});

it('rolls back form writes when a bridge callback fails', function(): void {
    expect(fn() => $this->importer->import($this->a, 0, sourceImportJson([sourceImportDefinition()]), function(): void {
        throw new RuntimeException('Bridge test failure.');
    }))->toThrow(RuntimeException::class, 'Bridge test failure.');

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($this->store->source($this->a)['generation'])->toBe('0');
});

it('does not reconnect and autocommit after the transaction connection is lost', function(): void {
    $killer = new CatalogueConnection();
    $id = (int) $this->db->scalar('SELECT CONNECTION_ID()');

    expect(fn() => $this->importer->import($this->a, 0, sourceImportJson([sourceImportDefinition()]), function() use($killer, $id): void {
        $killer->run($killer->sql('KILL CONNECTION %d', $id));
    }))->toThrow(RuntimeException::class, 'CATALOGUE_DATABASE_FAILED');

    $observer = new CatalogueConnection();

    expect($observer->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($observer->scalar($observer->sql("SELECT generation FROM `{$this->tables->sources}` WHERE id=%s", $this->a)))->toBe('0');
});

it('preserves Unicode definitions through the actual connection and table encoding', function(): void {
    $this->importer->import($this->a, 0, sourceImportJson([sourceImportDefinition('contact', 1, 'é🙂')]));

    $json = $this->db->scalar("SELECT definition_json FROM `{$this->tables->forms}`");

    expect(json_decode($json, false, 64, JSON_THROW_ON_ERROR)->name->en_US)->toBe('é🙂');
});

it('clears one real database source without deleting rows or another source', function(): void {
    $json = sourceImportJson([sourceImportDefinition()]);

    $this->importer->import($this->a, 0, $json);
    $this->importer->import($this->b, 0, $json);

    $before = $this->db->scalar($this->db->sql("SELECT id FROM `{$this->tables->forms}` WHERE source_id=%s", $this->a));

    (new SourceCatalogueClearer($this->store))->clear($this->a, 1);

    expect($this->db->scalar($this->db->sql("SELECT id FROM `{$this->tables->forms}` WHERE source_id=%s AND present=0 AND state='disabled'", $this->a)))->toBe($before);
    expect($this->db->scalar($this->db->sql("SELECT present FROM `{$this->tables->forms}` WHERE source_id=%s", $this->b)))->toBe('1');
});

it('upgrades legacy ASCII identity columns without changing stored records', function(): void {
    $this->importer->import($this->a, 0, sourceImportJson([sourceImportDefinition()]));

    $table = $this->tables->forms;
    $before = $this->db->rows("SELECT * FROM `{$table}`");

    $this->db->run("ALTER TABLE `{$table}` MODIFY id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, MODIFY source_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL");

    CatalogueSchema::install($this->db, $this->tables);

    expect($this->db->rows("SELECT * FROM `{$table}`"))->toBe($before);

    CatalogueSchema::verify($this->db, $this->tables);
});