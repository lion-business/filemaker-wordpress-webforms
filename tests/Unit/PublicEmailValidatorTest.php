<?php

declare(strict_types=1);

use FileMakerForms\Forms\Validators\PublicEmailValidator;

it('accepts normal public email addresses', function (string $email): void {
    expect((new PublicEmailValidator())->isValid($email))->toBeTrue();
})->with([
    'simple' => 'person@example.com',
    'subdomain' => 'person@mail.example.ch',
    'plus addressing' => 'person+newsletter@example.com',
    'uppercase domain' => 'person@EXAMPLE.CH',
    'punycode domain' => 'person@example.xn--p1ai'
]);

it('rejects invalid or non-public email addresses', function (string $email): void {
    expect((new PublicEmailValidator())->isValid($email))->toBeFalse();
})->with([
    'numeric tld regression' => 'bbb@134.56',
    'no tld' => 'person@example',
    'single character tld' => 'person@example.c',
    'empty local part' => '@example.com',
    'empty domain' => 'person@',
    'double dot domain' => 'person@example..com',
    'domain starts with hyphen' => 'person@-example.com',
    'domain ends with hyphen' => 'person@example-.com',
    'plain invalid value' => 'not-an-email'
]);