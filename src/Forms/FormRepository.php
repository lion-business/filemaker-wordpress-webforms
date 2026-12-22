<?php

namespace FileMakerForms\Forms;

use FileMakerForms\Database\FormsTable;
use RuntimeException;

defined('ABSPATH') || exit;

class FormRepository
{
    public function all(): array
    {
        global $wpdb;

        $table = FormsTable::name();
        $rows = $wpdb->get_results("SELECT id, filemaker_id, form_key, name, version, schema_version, schema_json, synced_at  FROM {$table} ORDER BY name ASC", ARRAY_A);

        if ($rows === null) {
            throw new RuntimeException("Unable to read synchronized FileMaker forms: $wpdb->last_error");
        }

        return array_map(fn(array $row): Form => $this->hydrate($row), $rows);
    }

    public function findById(int $id): ?Form 
    {
        if ($id <= 0) {
            return null;
        }

        global $wpdb;

        $table = FormsTable::name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, filemaker_id, form_key, name, version, schema_version, schema_json, synced_at FROM {$table} WHERE id = %d LIMIT 1", $id), ARRAY_A);

        if ($row === null) {
            return null;
        }

        return $this->hydrate(
            $row
        );
    }

    public function findByFileMakerId(int $filemakerId): ?Form 
    {
        if ($filemakerId <= 0) {
            return null;
        }

        global $wpdb;

        $table = FormsTable::name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, filemaker_id, form_key, name, version, schema_version, schema_json, synced_at FROM {$table} WHERE filemaker_id = %d LIMIT 1", $filemakerId), ARRAY_A);

        if ($row === null) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function upsert(array $form): string
    {
        global $wpdb;

        $table = FormsTable::name();
        $filemakerId = absint($form['filemaker_id'] ?? 0);

        if ($filemakerId <= 0) {
            throw new RuntimeException('Cannot save a form without a valid FileMaker ID.');
        }

        $formKey = (string) ($form['form_key'] ?? '');
        if ($formKey === '') {
            throw new RuntimeException('Cannot save a form without a form key.');
        }

        $schemaJson = wp_json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($schemaJson)) {
            throw new RuntimeException('Unable to encode the synchronized form schema.');
        }

        $existing = $wpdb->get_row($wpdb->prepare("SELECT id, schema_json FROM {$table} WHERE filemaker_id = %d LIMIT 1", $filemakerId), ARRAY_A);

        if ($wpdb->last_error !== '') {
            throw new RuntimeException("Unable to read synchronized FileMaker form: {$wpdb->last_error}");
        }

        $outcome = 'added';

        if ($existing !== null) {
            $previousSchema = json_decode((string) $existing['schema_json'], true);

            $outcome = $previousSchema === $form ? 'unchanged' : 'updated';
        }

        $data = [
            'filemaker_id' => $filemakerId,
            'form_key' => $formKey,
            'name' => (string) ($form['name'] ?? $formKey),
            'version' => absint($form['version'] ?? 1),
            'schema_version' => absint($form['schema_version'] ?? 1),
            'schema_json' => $schemaJson,
            'synced_at' => current_time('mysql', true)
        ];
        $formats = ['%d', '%s', '%s', '%d', '%d', '%s', '%s'];

        if ($existing !== null) {
            $result = $wpdb->update($table, $data, ['id' => (int) $existing['id']], $formats, ['%d']);
        } else {
            $result = $wpdb->insert($table, $data, $formats);
        }

        if ($result === false) {
            throw new RuntimeException("Unable to save synchronized FileMaker form: $wpdb->last_error");
        }

        return $outcome;
    }

    public function count(): int
    {
        global $wpdb;

        $table = FormsTable::name();
        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$table}");

        return (int) $count;
    }

    public function lastSyncedAt(): ?string
    {
        global $wpdb;

        $table = FormsTable::name();
        $value = $wpdb->get_var("SELECT MAX(synced_at)FROM {$table}");

        if (!is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime("$value UTC");
        if ($timestamp === false) {
            return $value;
        }

        return wp_date(get_option('date_format').' '.get_option('time_format'), $timestamp);
    }

    public function beginTransaction(): void
    {
        global $wpdb;

        $result = $wpdb->query('START TRANSACTION');

        if ($result === false) {
            throw new RuntimeException("Unable to start forms database transaction: {$wpdb->last_error}");
        }
    }

    public function commitTransaction(): void
    {
        global $wpdb;

        $result = $wpdb->query('COMMIT');

        if ($result === false) {
            throw new RuntimeException("Unable to commit forms database transaction: {$wpdb->last_error}");
        }
    }

    public function rollbackTransaction(): void
    {
        global $wpdb;
        
        $wpdb->query('ROLLBACK');
    }

    public function deleteExceptFileMakerIds(array $fileMakerIds): int 
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('absint', $fileMakerIds), fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        $sql = "DELETE FROM ".FormsTable::name()." WHERE filemaker_id NOT IN ($placeholders)";
        $prepared = $wpdb->prepare($sql, ...$ids);
        $result = $wpdb->query($prepared);

        if ($result === false) {
            throw new RuntimeException("Unable to remove stale FileMaker forms: {$wpdb->last_error}");
        }

        return (int) $result;
    }

    private function hydrate(array $row): Form 
    {
        $schema = json_decode((string) ($row['schema_json'] ?? ''), true);
        if (!is_array($schema)) {
            $schema = [];
        }

        return new Form(($row['id'] ?? 0), ($row['filemaker_id'] ?? 0), ($row['form_key'] ?? ''), ($row['name'] ?? ''), ($row['version'] ?? 1), ($row['schema_version'] ?? 1), $schema, ($row['synced_at'] ?? ''));
    }
}