<?php

declare(strict_types=1);

use FileMakerForms\Sync\Validators\FormCatalogValidator;

it('accepts a valid form catalog', function (): void {
    $validator = new FormCatalogValidator();
    $validator->assertValid([
        validCatalogForm(76, 'Analyse de budget'),
        validCatalogForm(77, 'Contact')
    ]);
    
    expect(true)->toBeTrue();
});

it('rejects an empty catalog by default', function (): void {
    expect(fn () => (new FormCatalogValidator())->assertValid([]))->toThrow(RuntimeException::class, 'FileMaker returned an empty forms catalog.');
});

it('can explicitly allow an empty catalog', function (): void {
    (new FormCatalogValidator())->assertValid([], true);
    
    expect(true)->toBeTrue();
});

it('rejects duplicate FileMaker ids', function (): void {
    expect(fn () => (new FormCatalogValidator())->assertValid([
        validCatalogForm(76, 'Form A'),
        validCatalogForm(76, 'Form B')
    ]))->toThrow(RuntimeException::class, 'Duplicate FileMaker form ID received: 76.');
});

it('rejects duplicate form keys', function (): void {
    expect(fn () => (new FormCatalogValidator())->assertValid([
        validCatalogForm(76, 'Contact'),
        validCatalogForm(77, 'Contact')
    ]))->toThrow(RuntimeException::class, 'Duplicate FileMaker form key received: Contact.');
});

it('rejects an invalid FileMaker id', function (): void {
    expect(fn () => (new FormCatalogValidator())->assertValid([
        validCatalogForm(0, 'Contact')
    ]))->toThrow(RuntimeException::class, 'A synchronized form has an invalid FileMaker ID.');
});

it('rejects an empty form key', function (): void {
    expect(fn () => (new FormCatalogValidator())->assertValid([
        validCatalogForm(76, '')
    ]))->toThrow(RuntimeException::class, 'A synchronized form has an empty form key.');
});