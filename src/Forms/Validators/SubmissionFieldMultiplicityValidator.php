<?php

namespace FileMakerForms\Forms\Validators;

use FileMakerForms\Forms\Form;
use RuntimeException;

defined('ABSPATH') || exit;

class SubmissionFieldMultiplicityValidator
{
    public function assertValid(string $rawBody, Form $form, array $fieldKeys): void 
    {
        $counts = [];

        foreach (explode('&', $rawBody) as $pair) {
            if ($pair === '') {
                continue;
            }

            $separator = strpos($pair, '=');
            $rawName = $separator === false ? $pair : substr($pair, 0, $separator);
            $name = urldecode($rawName);

            if ($name === '') {
                continue;
            }

            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        foreach ($fieldKeys as $key) {
            $input = $form->inputByKey($key);

            if (!$input) {
                continue;
            }

            $type = (string) ($input['type'] ?? 'text');

            if ($type === 'checkbox') {
                continue;
            }

            if ($type === 'hidden') {
                continue;
            }

            if (($counts[$key] ?? 0) > 1) {
                throw new RuntimeException('Duplicate submitted form field.');
            }
        }
    }
}