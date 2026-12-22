<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

final class ScriptSourceDefinition
{
    public function __construct(
        public string $connectionId,
        public string $database,
        public string $layout,
        public string $script,
        public ?string $parameter,
        public string $format,
        public ?string $legacyLocale
    ) {
        if (!CanonicalFormRecord::isUuid($connectionId) || !in_array($format, ['canonical', 'legacy'], true) || ($format === 'canonical' && $legacyLocale !== null)
            || ($format === 'legacy' && ($legacyLocale === null || preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $legacyLocale) !== 1))) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_CONFIGURATION_INVALID');
        }

        $names = [$database, $script];

        if ($layout !== '') {
            $names[] = $layout;
        }

        foreach ($names as $value) {
            if (trim($value) === '' || strlen($value) > 255 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0 || str_contains($value, '/') || str_contains($value, '\\') || in_array($value, ['.', '..'], true)) {
                throw new InvalidArgumentException('SCRIPT_SOURCE_CONFIGURATION_INVALID');
            }
        }

        if ($parameter !== null && (strlen($parameter) > DataApiTransport::MAX_SCRIPT_PARAMETER_BYTES || preg_match('//u', $parameter) !== 1 || str_contains($parameter, "\0"))) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_PARAMETER_INVALID');
        }
    }

    public function assertForConnector(string $connector): void
    {
        if ($connector === 'data_api') {
            if ($this->layout === '') {
                throw new InvalidArgumentException('SCRIPT_SOURCE_LAYOUT_REQUIRED');
            }

            return;
        }

        if ($connector === 'odata') {
            if ($this->layout !== '' || $this->format !== 'canonical' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $this->script,) !== 1) {
                throw new InvalidArgumentException('ODATA_SCRIPT_CONFIGURATION_INVALID');
            }

            return;
        }

        throw new InvalidArgumentException('SCRIPT_SOURCE_CONNECTOR_INVALID');
    }

    public function toJson(): string
    {
        return CanonicalDefinitionJson::encode((object) [
            'kind' => 'fm_forms.script_source',
            'schema_version' => 1,
            'connection_id' => $this->connectionId,
            'database' => $this->database,
            'layout' => $this->layout,
            'script' => $this->script,
            'parameter' => $this->parameter
        ]);
    }

    public static function fromJson(string $json, string $format, ?string $legacyLocale): self 
    {
        $document = (new StrictJsonDecoder())->decode($json, 16384);

        if (!$document instanceof stdClass) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_CONFIGURATION_INVALID');
        }

        $keys = array_keys(get_object_vars($document));
        sort($keys, SORT_STRING);

        if ($keys !== ['connection_id', 'database', 'kind', 'layout', 'parameter', 'schema_version', 'script'] || $document->kind !== 'fm_forms.script_source' || $document->schema_version !== 1
            || !is_string($document->connection_id) || !is_string($document->database) || !is_string($document->layout) || !is_string($document->script)
            || ($document->parameter !== null && !is_string($document->parameter))) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_CONFIGURATION_INVALID');
        }

        return new self($document->connection_id, $document->database, $document->layout, $document->script, $document->parameter, $format, $legacyLocale);
    }
}