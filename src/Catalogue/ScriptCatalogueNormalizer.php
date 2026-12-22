<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;

defined('ABSPATH') || exit;

final class ScriptCatalogueNormalizer
{
    /** @return array{json: string, mappings: stdClass} */
    public function normalize(string $json, ScriptSourceDefinition $definition): array 
    {
        if ($definition->format === 'canonical') {
            $catalogue = (new CanonicalCatalogueValidator())->validate($json);

            return ['json' => CanonicalDefinitionJson::encode($catalogue), 'mappings' => new stdClass()];
        }

        if ($definition->legacyLocale === null) {
            throw new ContractViolation('LEGACY_CONFIGURATION_INVALID');
        }

        $document = (new StrictJsonDecoder())->decode($json);

        if ($document instanceof stdClass && property_exists($document, 'forms')) {
            if (array_diff(array_keys(get_object_vars($document)), ['forms', 'success']) !== [] || (property_exists($document, 'success') && $document->success !== true)
                || !is_array($document->forms)) {
                throw new ContractViolation('LEGACY_CATALOGUE_INVALID');
            }

            $forms = $document->forms;
        } elseif ($document instanceof stdClass && property_exists($document, 'filemaker_id')) {
            $forms = [$document];
        } elseif (is_array($document) && array_is_list($document)) {
            $forms = $document;
        } else {
            throw new ContractViolation('LEGACY_CATALOGUE_INVALID');
        }

        return (new LegacyCatalogueAdapter())->convertExternal($forms, $definition->legacyLocale);
    }
}