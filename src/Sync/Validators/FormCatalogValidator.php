<?php

namespace FileMakerForms\Sync\Validators;

use RuntimeException;

defined('ABSPATH') || exit;

class FormCatalogValidator
{
    public function assertValid(array $forms, bool $allowEmpty = false): void 
    {
        if ($forms === [] && !$allowEmpty) {
            throw new RuntimeException('FileMaker returned an empty forms catalog. Sync aborted to protect the existing catalog.');
        }

        $seenFileMakerIds = [];
        $seenFormKeys = [];

        foreach ($forms as $form) {
            if (!is_array($form)) {
                throw new RuntimeException('Invalid synchronized form.');
            }

            $fileMakerId = (int) ($form['filemaker_id'] ?? 0);
            $formKey = trim((string) ($form['form_key'] ?? ''));

            if ($fileMakerId <= 0) {
                throw new RuntimeException('A synchronized form has an invalid FileMaker ID.');
            }

            if ($formKey === '') {
                throw new RuntimeException('A synchronized form has an empty form key.');
            }

            if (isset($seenFileMakerIds[$fileMakerId])) {
                throw new RuntimeException("Duplicate FileMaker form ID received: {$fileMakerId}.");
            }

            if (isset($seenFormKeys[$formKey])) {
                throw new RuntimeException("Duplicate FileMaker form key received: {$formKey}.");
            }

            $seenFileMakerIds[$fileMakerId] = true;
            $seenFormKeys[$formKey] = true;
        }
    }
}