<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class ConnectionDependencies
{
    public function __construct(private readonly CatalogueConnection $db, private readonly string $prefix) 
    {
        ConnectionSchema::table($prefix);
    }

    /**
     * Sources retain their dependency even when they currently contain no forms.
     * Disabled forms and retained targets also retain their dependency.
    */
    public function assertCanChange(int $siteId, string $connectionId): void
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($connectionId)) {
            throw new InvalidArgumentException('CONNECTION_SCOPE_INVALID');
        }

        $sources = $this->prefix.'fm_form_sources';
        $targets = $this->prefix.'fm_form_targets';

        if ($this->exists($sources)) {
            $this->assertNoReference($sources, "method IN ('assistant','script')", '$.connection_id', $connectionId);
        }

        if ($this->exists($targets)) {
            $this->assertNoReference($targets, $this->db->sql('site_id=%d', $siteId), '$.connectionId', $connectionId);
        }
    }

    private function exists(string $table): bool
    {
        $rows = $this->db->rows($this->db->sql('SHOW TABLE STATUS WHERE Name=%s', $table));

        if ($rows === []) {
            return false;
        }

        if (count($rows) !== 1 || strtolower((string) $rows[0]['Engine']) !== 'innodb') {
            throw new RuntimeException('CONNECTION_DEPENDENCY_STORAGE_INVALID');
        }

        return true;
    }

    /**
     * Table, scope and JSON path come only from the fixed calls above.
     * Invalid or incomplete configuration blocks a type change.
    */
    private function assertNoReference(string $table, string $scope, string $jsonPath, string $connectionId): void 
    {
        $sql = $this->db->sql("SELECT 1 FROM `{$table}` WHERE ({$scope}) AND (CASE WHEN JSON_VALID(configuration_json)=1 THEN  CASE WHEN JSON_TYPE(JSON_EXTRACT(configuration_json,%s))='STRING' 
            THEN JSON_UNQUOTE(JSON_EXTRACT(configuration_json,%s))=%s ELSE 1 END ELSE 1 END) LIMIT 1", $jsonPath, $jsonPath, $connectionId);

        if ($this->db->rows($sql) !== []) {
            throw new ContractViolation('CONNECTION_TYPE_IN_USE');
        }
    }
}