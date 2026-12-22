<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

final class OdbcDiscovery
{
    public function __construct(private readonly ConnectionStore $store, private readonly ?OdbcTransport $transport = null)
    {}

    /** @return list<string> */
    public function files(int $site, string $id, int $revision): array
    {
        $context = $this->context($site, $id, $revision);
        $this->tables($site, $id, $revision, $context['database']);

        return [$context['database']];
    }

    /** @return list<string> */
    public function tables(int $site, string $id, int $revision, string $database): array 
    {
        $rows = $this->read($site, $id, $revision, $database, 'SELECT "TableName" FROM "FileMaker_Tables" ORDER BY "TableName"');
        $names = [];

        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $name = $row['tablename'] ?? null;

            if (!is_string($name) || trim($name) === '' || strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0) {
                throw new RuntimeException('ODBC_METADATA_INVALID');
            }

            if (str_starts_with(strtolower($name), 'filemaker_') || strtolower($name) === 'script') {
                continue;
            }

            if (in_array($name, $names, true)) {
                throw new RuntimeException('ODBC_METADATA_INVALID');
            }

            $names[] = $name;
        }

        return $names;
    }

    public function tableMetadata(int $site, string $id, int $revision, string $database, string $table): stdClass 
    {
        if (!in_array($table, $this->tables($site, $id, $revision, $database), true)) {
            throw new RuntimeException('ODBC_TABLE_UNAVAILABLE');
        }

        $rows = $this->read($site, $id, $revision, $database, 'SELECT "FieldName","FieldType","FieldClass","FieldReps" FROM "FileMaker_Fields" WHERE "TableName" = ?', [$table]);
        $fields = [];
        $seen = [];

        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $name = $row['fieldname'] ?? null;
            $type = $row['fieldtype'] ?? null;

            if (!is_string($name) || !is_string($type) || trim($name) === '' || strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0 || isset($seen[$name])) {
                throw new RuntimeException('ODBC_METADATA_INVALID');
            }

            $seen[$name] = true;

            if (strtolower((string) ($row['fieldclass'] ?? '')) !== 'normal' || (string) ($row['fieldreps'] ?? '') !== '1' || in_array(strtoupper($name), ['ROWID', 'ROWMODID'], true)) {
                continue;
            }

            $result = match (strtoupper($type)) {
                'VARCHAR', 'CHAR', 'LONGVARCHAR', 'TEXT' => 'text',
                'NUMERIC', 'DECIMAL', 'INTEGER', 'SMALLINT',
                'BIGINT', 'REAL', 'FLOAT', 'DOUBLE' => 'number',
                'DATE' => 'date',
                'TIME' => 'time',
                default => null
            };

            if ($result !== null) {
                $fields[] = (object) ['name' => $name, 'type' => 'normal', 'result' => $result, 'maxRepeat' => 1];
            }
        }

        return (object) ['fieldMetaData' => $fields, 'valueLists' => []];
    }

    /** @return array{dsn: string, database: string, username: string, password: string} */
    private function context(int $site, string $id, int $revision, ?string $database = null): array 
    {
        $connection = $this->store->runtime($site, $id, $revision, 'odbc');
        $settings = OdbcSettings::fromJson($connection['base_url']);

        if ($database !== null) {
            $settings->assertDatabase($database);
        }

        return ['dsn' => $settings->dsn, 'database' => $settings->database, 'username' => $connection['username'], 'password' => $connection['password']];
    }

    /**
     * @param list<string> $parameters
     * @return list<array<string, mixed>>
     */
    private function read(int $site, string $id, int $revision, string $database, string $sql, array $parameters = []): array 
    {
        $context = $this->context($site, $id, $revision, $database);
        $rows = ($this->transport ?? new OdbcTransport())->read($context['dsn'], $context['username'], $context['password'], $sql, $parameters);

        $this->store->runtime($site, $id, $revision, 'odbc');

        return $rows;
    }
}