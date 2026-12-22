<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxMaintenance;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->previousInboxSchemaVersion = get_option(LocalInboxBootstrap::OPTION, null);

    LocalInboxMaintenance::deactivate();

    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    LocalInboxBootstrap::install($this->db, $this->tables);

    $this->store = new LocalInboxStore($this->db, $this->tables);
    $this->table = LocalInboxSchema::table($this->tables);
    $this->maintenance = new LocalInboxMaintenance($this->store);

    update_option(LocalInboxBootstrap::OPTION, '1', false);
});

afterEach(function(): void {
    LocalInboxMaintenance::deactivate();

    if ($this->previousInboxSchemaVersion === null) {
        delete_option(LocalInboxBootstrap::OPTION);
    } else {
        update_option(LocalInboxBootstrap::OPTION, $this->previousInboxSchemaVersion, false);
    }

    if (isset($this->tables, $this->db) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        $table = LocalInboxSchema::table($this->tables);
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
    }
});

it('schedules one hourly event across repeated initialization', function(): void {
    $this->maintenance->schedule();

    $first = wp_next_scheduled(LocalInboxMaintenance::HOOK);
    expect($first)->toBeInt();

    $this->maintenance->schedule();

    expect(wp_next_scheduled(LocalInboxMaintenance::HOOK))->toBe($first);
    expect(wp_get_schedule(LocalInboxMaintenance::HOOK))->toBe('hourly');

    LocalInboxMaintenance::deactivate();

    expect(wp_next_scheduled(LocalInboxMaintenance::HOOK))->toBeFalse();
});

it('does not schedule cleanup before the schema checkpoint exists', function(): void {
    delete_option(LocalInboxBootstrap::OPTION);

    $this->maintenance->schedule();

    expect(wp_next_scheduled(LocalInboxMaintenance::HOOK))->toBeFalse();
});

it('erases expired answers then purges their marker after thirty days', function(): void {
    $entry = inboxTestEntry(['policy' => new LocalInboxPolicy(30)]);

    $this->store->save($entry);
    $this->maintenance->run($entry->expiresAt - 1);

    expect($this->db->scalar("SELECT payload_json FROM `{$this->table}`"))->toBe($entry->payloadJson);

    $this->maintenance->run($entry->expiresAt);

    $row = $this->db->rows("SELECT state,payload_json,binding_digest,purge_after FROM `{$this->table}`")[0];

    expect($row['state'])->toBe('erased');
    expect($row['payload_json'])->toBe('');
    expect($row['binding_digest'])->toBe('');
    expect((int) $row['purge_after'])->toBe($entry->expiresAt + LocalInboxPolicy::DEDUPLICATION_SECONDS);

    $purgeAt = (int) $row['purge_after'];

    $this->maintenance->run($purgeAt - 1);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('1');

    $this->maintenance->run($purgeAt);

    expect($this->db->scalar("SELECT COUNT(*) FROM `{$this->table}`"))->toBe('0');
});

it('preserves manual-retention answers during cleanup and deactivation', function(): void {
    $entry = inboxTestEntry(['policy' => new LocalInboxPolicy(0)]);

    $this->store->save($entry);
    $this->maintenance->schedule();
    $this->maintenance->run($entry->receivedAt + 400 * 86400);

    LocalInboxMaintenance::deactivate();

    expect(wp_next_scheduled(LocalInboxMaintenance::HOOK))->toBeFalse();

    expect($this->db->scalar("SELECT payload_json FROM `{$this->table}`"))->toBe($entry->payloadJson);
    expect($this->db->scalar("SELECT state FROM `{$this->table}`"))->toBe('stored');
});