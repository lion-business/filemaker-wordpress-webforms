<?php

namespace FileMakerForms\Forms;

defined('ABSPATH') || exit;

class SubmissionHiddenValueResolver
{
    public function resolve(array $input): string 
    {
        $value = $input['default'] ?? '';

        if (!is_scalar($value)) {
            return '';
        }

        return (string) $value;
    }
}