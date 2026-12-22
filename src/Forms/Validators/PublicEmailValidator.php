<?php

namespace FileMakerForms\Forms\Validators;

defined('ABSPATH') || exit;

class PublicEmailValidator
{
    public function isValid(string $email): bool 
    {
        $email = trim($email);
        
        if ($email === '' || strlen($email) > 254) {
            return false;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $atPosition = strrpos($email, '@');

        if ($atPosition === false) {
            return false;
        }

        $domain = strtolower(substr($email, $atPosition + 1));

        if ($domain === '' || !str_contains($domain, '.')) {
            return false;
        }

        $labels = explode('.', $domain);

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63 || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }

        $tld = end($labels);

        if (!is_string($tld)) {
            return false;
        }

        return preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/i', $tld) === 1;
    }
}