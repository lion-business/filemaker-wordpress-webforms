<?php

namespace FileMakerForms\Forms;

defined('ABSPATH') || exit;

class Form
{
    public function __construct(
        public int $id,
        public int $filemakerId,
        public string $key,
        public string $name,
        public int $version,
        public int $schemaVersion,
        public array $schema,
        public string $syncedAt
    ) 
    {}

    public function inputs(): array
    {
        $inputs = $this->schema['inputs'] ?? [];

        return is_array($inputs) ? $inputs : [];
    }

    public function inputByKey(string $key): ?array 
    {
        foreach ($this->inputs() as $input) {
            if (!is_array($input)) {
                continue;
            }

            if ((string) ($input['key'] ?? '') === $key) {
                return $input;
            }
        }

        return null;
    }

    public function toSummaryArray(): array
    {
        return [
            'id' => $this->id,
            'filemaker_id' => $this->filemakerId,
            'form_key' => $this->key,
            'name' => $this->name,
            'version' => $this->version
        ];
    }

    public function toEditorArray(): array
    {
        return [
            'id' => $this->id,
            'filemaker_id' => $this->filemakerId,
            'form_key' => $this->key,
            'name' => $this->name,
            'version' => $this->version,
            'schema_version' => $this->schemaVersion,
            'introduction' => (string) ($this->schema['introduction'] ?? ''),
            'inputs' => $this->inputs()
        ];
    }
}