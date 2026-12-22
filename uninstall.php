<?php

declare(strict_types=1);

defined('ABSPATH') && defined('WP_UNINSTALL_PLUGIN') || exit;

if (is_multisite()) {
    return;
}

$cleared = wp_clear_scheduled_hook('filemaker_forms_local_inbox_cleanup', [], true);

if (is_wp_error($cleared) || wp_next_scheduled('filemaker_forms_local_inbox_cleanup') !== false) {
    throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_SCHEDULE_FAILED');
}

$server = untrailingslashit(trim((string) get_option('filemaker_forms_server_url', '')));
$database = trim((string) get_option('filemaker_forms_database', ''));
$username = (string) get_option('filemaker_forms_username', '');
$password = (string) get_option('filemaker_forms_password', '');
$fingerprint = hash_hmac('sha256', "$server|$database|$username|$password", wp_salt('auth'));

delete_transient('filemaker_forms_token_'.substr($fingerprint, 0, 40));

unset($password, $username, $fingerprint);

global $wpdb;

$tokenPrefix = '_transient_filemaker_forms_token_';

while (true) {
    $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM `{$wpdb->options}` WHERE option_name LIKE %s ORDER BY option_name LIMIT 100", $wpdb->esc_like($tokenPrefix).'%'));

    if ($wpdb->last_error !== '') {
        throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_TOKEN_SCAN_FAILED');
    }

    if ($names === []) {
        break;
    }

    foreach ($names as $name) {
        $key = substr((string) $name, strlen('_transient_'));

        delete_transient($key);
        delete_option('_transient_'.$key);
        delete_option('_transient_timeout_'.$key);

        if (get_option('_transient_'.$key, null) !== null) {
            throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_TOKEN_DELETE_FAILED');
        }
    }
}

if (preg_match('/^[A-Za-z0-9_]{1,36}$/D', $wpdb->prefix) !== 1) {
    throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_PREFIX_INVALID');
}

$connectionsTable = $wpdb->prefix.'fm_form_connections';
$existingTable = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($connectionsTable)));

if ($wpdb->last_error !== '') {
    throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_CONNECTION_SCAN_FAILED');
}

if ($existingTable !== null) {
    $changed = $wpdb->query("UPDATE `{$connectionsTable}` SET secret_box='',enabled=0,revision=CASE WHEN revision<9007199254740991 THEN revision+1 ELSE revision END WHERE secret_box<>'' OR enabled<>0");

    if ($changed === false) {
        throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_CONNECTION_CLEAR_FAILED');
    }
}

foreach (['filemaker_forms_username', 'filemaker_forms_password'] as $option) {
    delete_option($option);

    if (get_option($option, null) !== null) {
        throw new RuntimeException('FILEMAKER_FORMS_UNINSTALL_CREDENTIAL_DELETE_FAILED');
    }
}