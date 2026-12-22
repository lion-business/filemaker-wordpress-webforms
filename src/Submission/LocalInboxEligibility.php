<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;

defined('ABSPATH') || exit;

final class LocalInboxEligibility
{
    public function validate(CanonicalFormRecord $form): stdClass
    {
        if ($form->state !== 'active' || !$form->present) {
            throw new ContractViolation('FORM_UNAVAILABLE');
        }

        $prefix = '{"kind":"fm_forms.catalogue","schema_version":1,"forms":[';
        $suffix = ']}';

        if (strlen($form->definitionJson) > StrictJsonDecoder::MAX_BYTES - strlen($prefix.$suffix)) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        $catalogue = (new CanonicalCatalogueValidator())->validate($prefix.$form->definitionJson.$suffix);
        $definition = $catalogue->forms[0];

        if ($definition->key !== $form->key || $definition->revision !== $form->revision) {
            throw new ContractViolation('FORM_DEFINITION_INVALID');
        }

        foreach ($definition->fields as $field) {
            if ($field->type === 'password') {
                throw new ContractViolation('INBOX_PASSWORD_FIELD_UNSUPPORTED');
            }
        }

        return $definition;
    }
}