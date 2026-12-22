<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionSecretCipher;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Submission\LocalInboxBootstrap;
use FileMakerForms\Submission\LocalInboxMaintenance;
use FileMakerForms\Submission\LocalInboxSchema;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionTables;

beforeEach(function(): void {
    $this->savedOptions = [];

    foreach (['filemaker_forms_server_url', 'filemaker_forms_database', 'filemaker_forms_username', 'filemaker_forms_password', 'filemaker_forms_inbox_retention_days'] as $name) {
        $this->savedOptions[$name] = get_option($name, null);
    }

    $this->tables = new SubmissionTables('fmwt_'.bin2hex(random_bytes(6)).'_');
    $this->db = new CatalogueConnection();

    ConnectionSchema::install($this->db, $this->tables->prefix);
    LocalInboxBootstrap::install($this->db, $this->tables);

    $this->table = LocalInboxSchema::table($this->tables);
    $this->entry = inboxAdminEntry();
    (new LocalInboxStore($this->db, $this->tables))->save($this->entry);

    $this->httpCalls = 0;
    $this->httpFilter = function() {
        $this->httpCalls++;

        return new WP_Error('UNEXPECTED_UNINSTALL_HTTP');
    };

    add_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);

    LocalInboxMaintenance::deactivate();
});

afterEach(function(): void {
    remove_filter('pre_http_request', $this->httpFilter, PHP_INT_MAX);
    LocalInboxMaintenance::deactivate();

    foreach ($this->savedOptions as $name => $value) {
        delete_option($name);

        if ($value !== null) {
            update_option($name, $value, false);
        }
    }

    if (isset($this->tokenKey)) {
        delete_transient($this->tokenKey);
    }

    if (isset($this->oldTokenKey)) {
        delete_option('_transient_'.$this->oldTokenKey);
        delete_option('_transient_timeout_'.$this->oldTokenKey);
    }

    if (isset($this->tables, $this->db) && str_starts_with($this->tables->prefix, 'fmwt_')) {
        $table = LocalInboxSchema::table($this->tables);
        $this->db->run("DROP TABLE IF EXISTS `{$table}`");
        
        $connectionsTable = ConnectionSchema::table($this->tables->prefix);
        $this->db->run("DROP TABLE IF EXISTS `{$connectionsTable}`");
    }

    if (isset($this->db)) {
        $this->db->close();
    }
});

it('removes credentials tokens and scheduling while preserving local data', function(): void {
    $server = 'https://filemaker.invalid';
    $database = 'UninstallTest';
    $username = 'uninstall-test-user';
    $password = 'uninstall-test-password';

    update_option('filemaker_forms_server_url', $server, false);
    update_option('filemaker_forms_database', $database, false);
    update_option('filemaker_forms_username', $username, false);
    update_option('filemaker_forms_password', $password, false);
    update_option('filemaker_forms_inbox_retention_days', 90, false);

    $fingerprint = hash_hmac('sha256', "$server|$database|$username|$password", wp_salt('auth'));

    $this->tokenKey = 'filemaker_forms_token_'.substr($fingerprint, 0, 40);
    set_transient($this->tokenKey, 'test-current-token', 900);

    $this->oldTokenKey = 'filemaker_forms_token_'.bin2hex(random_bytes(20));

    add_option('_transient_'.$this->oldTokenKey, 'test-historical-token', '', false);
    add_option('_transient_timeout_'.$this->oldTokenKey, time() + 900, '', false);

    expect(wp_schedule_event(time() + 60, 'hourly', LocalInboxMaintenance::HOOK))->toBeTrue();

    if (!defined('WP_UNINSTALL_PLUGIN')) {
        define('WP_UNINSTALL_PLUGIN', 'filemaker-forms/filemaker-forms.php');
    }

    $connections = new ConnectionStore($this->db, $this->tables->prefix, static fn(): ConnectionSecretCipher => new ConnectionSecretCipher(str_repeat('k', 32)));
    $named = $connections->save(get_current_blog_id(), null, 0, 'Named connection', 'https://filemaker.invalid', true, 'replace', 'named-user', 'named-password');

    global $wpdb;

    $previousPrefix = $wpdb->prefix;

    try {
        $wpdb->prefix = $this->tables->prefix;

        require dirname(__DIR__, 2).'/uninstall.php';
    } finally {
        $wpdb->prefix = $previousPrefix;
    }

    $remainingConnection = $connections->find(get_current_blog_id(), $named['id']);

    expect($remainingConnection['name'])->toBe('Named connection');
    expect($remainingConnection['enabled'])->toBeFalse();
    expect($remainingConnection['has_credentials'])->toBeFalse();
    expect($remainingConnection['revision'])->toBe(2);

    expect(get_option('filemaker_forms_username', null))->toBeNull();
    expect(get_option('filemaker_forms_password', null))->toBeNull();
    expect(get_transient($this->tokenKey))->toBeFalse();
    expect(get_option('_transient_'.$this->oldTokenKey, null))->toBeNull();
    expect(get_option('_transient_timeout_'.$this->oldTokenKey, null))->toBeNull();
    expect(wp_next_scheduled(LocalInboxMaintenance::HOOK))->toBeFalse();
    expect(get_option('filemaker_forms_server_url'))->toBe($server);
    expect(get_option('filemaker_forms_database'))->toBe($database);
    expect((int) get_option('filemaker_forms_inbox_retention_days'))->toBe(90);

    $rows = $this->db->rows("SELECT state,payload_json FROM `{$this->table}`");

    expect($rows)->toHaveCount(1);
    expect($rows[0]['state'])->toBe('stored');
    expect($rows[0]['payload_json'])->toBe($this->entry->payloadJson);
    expect($this->httpCalls)->toBe(0);
});