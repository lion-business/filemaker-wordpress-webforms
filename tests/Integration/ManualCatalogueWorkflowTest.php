<?php
declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;

beforeEach(function(): void {
    $this->tables = new CatalogueTables('fmwt_'.bin2hex(random_bytes(6)).'_');

    $this->db = new CatalogueConnection();
    CatalogueSchema::install($this->db, $this->tables);

    $this->store = new WordPressCatalogueStore($this->db, $this->tables);
    $this->workflow = manualWorkflowTest($this->store);
    $this->scope = str_repeat('s', 64);
    $this->source = $this->workflow->createSource('Manual Україна עברית');
    $this->json = sourceImportJson([sourceImportDefinition()]);
});

afterEach(function(): void {
    if (!isset($this->tables, $this->db) || !str_starts_with($this->tables->prefix, 'fmwt_')) {
        return;
    }

    foreach ([$this->tables->legacyMap, $this->tables->forms, $this->tables->sources] as $table) {
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('previews without catalogue writes then applies exactly the reviewed changes as Draft', function(): void {
    $preview = $this->workflow->preview($this->source, $this->json, 1, $this->scope, 1000);

    expect($preview['counts']['added'])->toBe(1);
    expect($preview['changes'])->toBe([['key' => 'contact', 'action' => 'added', 'from' => null, 'to' => 1]]);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
    expect($this->store->source($this->source)['generation'])->toBe('0');

    $result = $this->workflow->apply($this->source, $this->json, $preview['token'], 1, $this->scope, 1001);

    expect($result)->toBe($preview['counts']);

    $row = $this->db->rows("SELECT state,present FROM `{$this->tables->forms}`")[0];

    expect($row)->toBe(['state' => 'draft', 'present' => '1']);
    expect($this->store->source($this->source)['generation'])->toBe('1');
});

it('rejects token replay after a successful import', function(): void {
    $p = $this->workflow->preview($this->source, $this->json, 1, $this->scope, 1000);
    
    $this->workflow->apply($this->source, $this->json, $p['token'], 1, $this->scope, 1001);

    expect(fn() => $this->workflow->apply($this->source, $this->json, $p['token'], 1, $this->scope, 1002))->toThrow(ContractViolation::class, 'SOURCE_CHANGED');

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('1');
});

it('rejects edited JSON before any source change', function(): void {
    $p = $this->workflow->preview($this->source, $this->json, 1, $this->scope, 1000);

    expect(fn() => $this->workflow->apply($this->source, $this->json.' ', $p['token'], 1, $this->scope, 1001))->toThrow(ContractViolation::class, 'IMPORT_PREVIEW_INVALID');

    expect($this->store->source($this->source)['generation'])->toBe('0');

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('rechecks source method under the source lock', function(): void {
    $p = $this->workflow->preview($this->source, $this->json, 1, $this->scope, 1000);

    $this->db->run($this->db->sql("UPDATE `{$this->tables->sources}` SET method='script' WHERE id=%s", $this->source));

    expect(fn() => $this->workflow->apply($this->source, $this->json, $p['token'], 1, $this->scope, 1001))->toThrow(ContractViolation::class, 'SOURCE_NOT_MANUAL');

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->tables->forms}`"))->toBe('0');
});

it('does not let manual preview target existing unassigned or legacy sources', function(bool $legacy): void {
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    $this->store->createSource($id, 'Existing', $legacy ? 'en_US' : null);

    expect(fn() => $this->workflow->preview($id, $this->json, 1, $this->scope, 1000))->toThrow(ContractViolation::class, 'SOURCE_NOT_MANUAL');
})->with([true, false]);

it('lists only manual sources with a bounded cursor', function(): void {
    $other = $this->workflow->createSource('Other');

    $this->store->createSource('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'API');

    $first = $this->workflow->sources(null, 1);
    expect($first['rows'])->toHaveCount(1);
    expect($first['rows'][0]['name'])->toBe('Manual Україна עברית');
    expect($first['next'])->toBe($this->source);

    $second = $this->workflow->sources($first['next'], 1);
    expect($second['rows'][0]['id'])->toBe($other);
    expect($second['next'])->toBeNull();
});

it('upgrades existing source metadata without reclassifying it as manual', function(): void {
    $this->db->run("ALTER TABLE `{$this->tables->sources}` DROP COLUMN method");

    $before = $this->db->rows("SELECT id,name,format,generation FROM `{$this->tables->sources}`");

    CatalogueSchema::install($this->db, $this->tables);
    CatalogueSchema::install($this->db, $this->tables);

    expect($this->db->rows("SELECT id,name,format,generation FROM `{$this->tables->sources}`"))->toBe($before);
    expect($this->store->source($this->source)['method'])->toBe('unassigned');
    expect($this->workflow->sources()['rows'])->toBe([]);
});

it('applies only within the reviewed source', function(): void {
    $other = $this->workflow->createSource('Other');
    $p = $this->workflow->preview($this->source, $this->json, 1, $this->scope, 1000);

    $this->workflow->apply($this->source, $this->json, $p['token'], 1, $this->scope, 1001);

    expect($this->db->scalar($this->db->sql("SELECT COUNT(*) FROM `{$this->tables->forms}` WHERE source_id=%s", $other)))->toBe('0');
    expect($this->store->source($other)['generation'])->toBe('0');
});