<?php

namespace FileMakerForms\Forms\Validators;

use FileMakerForms\Forms\Form;
use JsonException;
use RuntimeException;

defined('ABSPATH') || exit;

class SubmissionSignatureValidator
{
    public function __construct(private string $secret) 
    {
        if ($this->secret === '') {
            throw new RuntimeException('Submission signature secret cannot be empty.');
        }
    }

    public function verifiedFieldKeys(Form $form, string $rawFields, string $signature): array 
    {
        $signature = strtolower(trim($signature));

        if (!preg_match('/^[a-f0-9]{64}$/', $signature)) {
            throw new RuntimeException('Invalid form field signature.');
        }

        $expected = hash_hmac('sha256', "$form->id|$rawFields", $this->secret);

        if (!hash_equals($expected, $signature)) {
            throw new RuntimeException('The submitted form structure was modified.');
        }

        try {
            $decoded = json_decode($rawFields, true, 512, JSON_THROW_ON_ERROR);

        } catch (JsonException $e) {
            throw new RuntimeException('Invalid form field list.', 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid form field list.');
        }

        if (count($decoded) > 200) {
            throw new RuntimeException('The form contains too many fields.');
        }

        $keys = [];

        foreach ($decoded as $rawKey) {
            if (!is_string($rawKey) && !is_int($rawKey)) {
                throw new RuntimeException('Invalid form field key.');
            }

            $key = trim((string) $rawKey);

            if ($key === '') {
                throw new RuntimeException('Invalid empty form field key.');
            }

            if ($form->inputByKey($key) === null) {
                throw new RuntimeException('Unknown FileMaker form field.');
            }

            $keys[] = $key;
        }

        return array_values(array_unique($keys));
    }

    public function verifyInstance(Form $form, string $instance, string $signature): string 
    {
        $instance = strtolower(trim($instance));
        $signature = strtolower(trim($signature));

        if (!preg_match('/^[a-f0-9]{24}$/', $instance)) {
            throw new RuntimeException('Invalid form instance.');
        }

        if (!preg_match('/^[a-f0-9]{64}$/', $signature)) {
            throw new RuntimeException('Invalid form instance signature.');
        }

        $expected = hash_hmac('sha256', "$form->id|$instance", $this->secret);

        if (!hash_equals($expected, $signature)) {
            throw new RuntimeException('The submitted form instance was modified.');
        }

        return $instance;
    }

    public function signFields(Form $form, string $rawFields): string 
    {
        return hash_hmac('sha256', "$form->id|$rawFields", $this->secret);
    }

    public function signInstance(Form $form, string $instance): string 
    {
        return hash_hmac('sha256', "$form->id|$instance", $this->secret);
    }

    public function signResultInstance(Form $form, string $instance): string 
    {
        return hash_hmac('sha256', "result|{$form->id}|$instance", $this->secret);
    }

    public function verifyResultInstance(Form $form, string $instance, string $signature): string 
    {
        $instance = strtolower(trim($instance));
        $signature = strtolower(trim($signature));

        if (!preg_match('/^[a-f0-9]{24}$/', $instance)) {
            throw new RuntimeException('Invalid result target instance.');
        }

        if (!preg_match('/^[a-f0-9]{64}$/', $signature)) {
            throw new RuntimeException('Invalid result target signature.');
        }

        $expected = $this->signResultInstance($form, $instance);

        if (!hash_equals($expected, $signature)) {
            throw new RuntimeException('The result target was modified.');
        }

        return $instance;
    }
}