<?php

declare(strict_types=1);

namespace FileMakerForms\Editor;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;

defined('ABSPATH') || exit;

final class WordPressEditorCatalogue
{
    public const MAX_PAGE = 20;
    public const MAX_PAGE_BYTES = 2097152;

    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables) 
    {}

    /** @return array{records: list<CanonicalFormRecord>, next: ?string} */
    public function page(?string $after = null, int $limit = 20): array
    {
        if ($limit < 1 || $limit > self::MAX_PAGE || ($after !== null && !CanonicalFormRecord::isUuid($after))) {
            throw new ContractViolation('EDITOR_QUERY_INVALID');
        }

        CatalogueSchema::verify($this->db, $this->tables);

        $ids = $this->db->rows($this->db->sql("SELECT id FROM `{$this->tables->forms}` WHERE present=1 AND id>%s ORDER BY id LIMIT %d", $after ?? '', $limit + 1));
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        $records = [];
        $remaining = self::MAX_PAGE_BYTES;

        foreach ($ids as $row) {
            $record = $this->read((string) $row['id'], min($remaining, StrictJsonDecoder::MAX_BYTES));

            if ($record !== null) {
                $remaining -= strlen($record->definitionJson);
                $records[] = $record;
            }
        }

        return ['records' => $records, 'next' => $more ? (string) $ids[count($ids) - 1]['id'] : null];
    }

    public function find(string $id): ?CanonicalFormRecord
    {
        if (!CanonicalFormRecord::isUuid($id)) {
            throw new ContractViolation('EDITOR_QUERY_INVALID');
        }

        CatalogueSchema::verify($this->db, $this->tables);

        return $this->read($id, StrictJsonDecoder::MAX_BYTES);
    }

    private function read(string $id, int $budget): ?CanonicalFormRecord
    {
        $rows = $this->db->rows($this->db->sql("SELECT id,source_id,form_key,revision,state,present, LEFT(CAST(definition_json AS BINARY),%d) AS definition_json FROM `{$this->tables->forms}` WHERE id=%s AND present=1 LIMIT 1", $budget + 1, $id));

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];
        $json = (string) $row['definition_json'];

        if (strlen($json) > $budget) {
            throw new ContractViolation('EDITOR_CATALOGUE_TOO_LARGE');
        }

        return new CanonicalFormRecord((string) $row['id'], (string) $row['source_id'], (string) $row['form_key'], (int) $row['revision'], $json, (string) $row['state'], (bool) $row['present']);
    }
}