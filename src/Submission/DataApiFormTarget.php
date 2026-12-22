<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

class DataApiFormTarget
{
    /**
     * @param array<string, string> $mapping
     */
    public function __construct(
        public readonly string $connectionId,
        public readonly string $database,
        public readonly string $layout,
        public readonly string $mode,
        public readonly array $mapping,
        public string $script = '',
        public string $scriptParameter = '',
        public string $scriptPayload = 'manual'
    ) {
        if (!CanonicalFormRecord::isUuid($connectionId)) {
            throw new ContractViolation('TARGET_CONNECTION_INVALID');
        }

        if (!in_array($mode, ['layout', 'layout_script', 'table', 'odata_script'], true)) {
            throw new ContractViolation('TARGET_MODE_INVALID');
        }

        if (!$this->validName($database) || ($mode !== 'odata_script' && !$this->validName($layout))) {
            throw new ContractViolation('TARGET_CONTEXT_INVALID');
        }

        if (!in_array($scriptPayload, ['manual', 'all_fields'], true)) {
            throw new ContractViolation('TARGET_PAYLOAD_INVALID');
        }

        if ($scriptPayload === 'all_fields' && $scriptParameter !== '') {
            throw new ContractViolation('TARGET_PARAMETER_UNEXPECTED');
        }

        if (in_array($mode, ['layout', 'table'], true) && ($script !== '' || $scriptParameter !== '' || $scriptPayload !== 'manual')) {
            throw new ContractViolation('TARGET_SCRIPT_UNEXPECTED');
        }

        if ($mode === 'layout_script' && !$this->validName($script)) {
            throw new ContractViolation('TARGET_SCRIPT_REQUIRED');
        }

        if ($mode === 'odata_script') {
            if ($layout !== '' || $mapping !== [] || $scriptPayload !== 'all_fields') {
                throw new ContractViolation('TARGET_SCRIPT_CONFIGURATION_INVALID');
            }

            if (strlen($script) > 255 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $script) !== 1) {
                throw new ContractViolation('TARGET_SCRIPT_REQUIRED');
            }
        }

        if ($mode === 'table') {
            $resource = strtolower($layout);

            if (str_starts_with($resource, 'filemaker_') || $resource === 'script' || str_starts_with($resource, 'script.') || str_starts_with($resource, '$') || str_contains($layout, '/') || str_contains($layout, '\\') 
                || in_array($layout, ['.', '..'], true)) {
                throw new ContractViolation('TARGET_CONTEXT_INVALID');
            }
        }

        if (strlen($scriptParameter) > 2048 || preg_match('//u', $scriptParameter) !== 1 || str_contains($scriptParameter, "\0")) {
            throw new ContractViolation('TARGET_PARAMETER_INVALID');
        }

        if ($mapping === [] && $mode !== 'odata_script') {
            throw new ContractViolation('TARGET_MAPPING_REQUIRED');
        }

        $destinations = [];

        foreach ($mapping as $key => $destination) {
            if ($key === '' || !$this->validName($destination)) {
                throw new ContractViolation('TARGET_MAPPING_INVALID');
            }

            $destinationKey = "field:{$destination}";

            if (isset($destinations[$destinationKey])) {
                throw new ContractViolation('TARGET_MAPPING_DUPLICATE');
            }

            $destinations[$destinationKey] = true;
        }
    }

    public function assertForConnector(string $connector): void
    {
        $allowed = match ($connector) {
            'data_api' => ['layout', 'layout_script'],
            'odata' => ['table', 'odata_script'],
            'odbc' => ['table'],
            default => []
        };

        if (!in_array($this->mode, $allowed, true)) {
            throw new ContractViolation('TARGET_CONNECTOR_MISMATCH');
        }
    }

    /** @param list<string> $fieldKeys */
    public function assertMatches(array $fieldKeys): void
    {
        foreach ($this->mapping as $key => $destination) {
            if (!in_array($key, $fieldKeys, true)) {
                throw new ContractViolation('TARGET_NEEDS_REMAPPING');
            }
        }
    }

    private function validName(string $name): bool
    {
        return trim($name) !== '' && strlen($name) <= 255 && preg_match('//u', $name) === 1 && preg_match('/[\x00-\x1F\x7F]/', $name) === 0;
    }
}