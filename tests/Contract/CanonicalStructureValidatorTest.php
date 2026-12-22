<?php

declare(strict_types=1);

use FileMakerForms\Contracts\CanonicalStructureValidator;
use FileMakerForms\Contracts\ContractViolation;

function canonicalStructureExample(string $name): stdClass
{
    $json = file_get_contents(dirname(__DIR__).'/Fixtures/Contracts/examples.json');

    return json_decode($json, false, 64, JSON_THROW_ON_ERROR)->{$name};
}

it('structurally validates each documented example through the raw boundary', function(string $contract, string $example): void {
    $document = canonicalStructureExample($example);
    $json = json_encode($document, JSON_THROW_ON_ERROR);
    $validated = (new CanonicalStructureValidator())->validate($json, $contract);

    expect(json_encode($validated, JSON_THROW_ON_ERROR))->toBe($json);
})->with([
    ['catalogue', 'catalogue'],
    ['catalogue', 'multiform_catalogue'],
    ['submission', 'submission'],
    ['result', 'accepted'],
    ['result', 'rejected'],
    ['result', 'error'],
    ['result', 'unknown']
]);

it('rejects the wrong trusted contract selection', function(): void {
    $json = json_encode(canonicalStructureExample('submission'), JSON_THROW_ON_ERROR);

    expect(fn() => (new CanonicalStructureValidator())->validate($json, 'catalogue'))->toThrow(ContractViolation::class, 'CONTRACT_KIND_MISMATCH');
    expect(fn() => (new CanonicalStructureValidator())->validate($json, 'https://example.invalid/schema'))->toThrow(InvalidArgumentException::class);
});

it('requires an integer supported version', function(mixed $version): void {
    $document = canonicalStructureExample('catalogue');
    $document->schema_version = $version;

    expect(fn() => (new CanonicalStructureValidator())->validate(json_encode($document, JSON_THROW_ON_ERROR), 'catalogue'))->toThrow(ContractViolation::class, 'CONTRACT_VERSION_UNSUPPORTED');
})->with([2, '1', 1.5, null, true]);

it('rejects schema violations without exposing input or remote schema details', function(string $property): void {
    $document = canonicalStructureExample('catalogue');
    $document->{$property} = 'https://example.invalid/password=private';

    try {
        (new CanonicalStructureValidator())->validate(json_encode($document, JSON_THROW_ON_ERROR), 'catalogue');

        test()->fail('Expected schema rejection.');
    } catch (ContractViolation $e) {
        expect($e->details())->toBe([
            'code' => 'CONTRACT_SCHEMA_INVALID',
            'path' => '',
            'offset' => null
        ]);
        expect($e->getMessage())->not->toContain('private');
        expect($e->getPrevious())->toBeNull();
    }
})->with(['$schema', '$ref', 'connection_id']);

it('retains the distinction between an object and an array', function(): void {
    $document = canonicalStructureExample('submission');
    $document->values = [];

    expect(fn() => (new CanonicalStructureValidator())->validate(json_encode($document, JSON_THROW_ON_ERROR), 'submission'))->toThrow(ContractViolation::class, 'CONTRACT_SCHEMA_INVALID');
    expect(fn() => (new CanonicalStructureValidator())->validate('[]', 'catalogue'))->toThrow(ContractViolation::class, 'CONTRACT_OBJECT_REQUIRED');
});

it('applies the trusted contract byte limit', function(string $contract, int $limit): void {
    expect(fn() => (new CanonicalStructureValidator())->validate(str_repeat(' ', $limit + 1), $contract))->toThrow(ContractViolation::class, 'JSON_TOO_LARGE');
})->with([
    ['catalogue', 1048576],
    ['submission', 262144],
    ['result', 65536]
]);

it('rejects duplicates before the schema can use a last-wins value', function(): void {
    $json = '{"kind":"fm_forms.catalogue","schema_version":2,"schema_version":1,"forms":[]}';

    expect(fn() => (new CanonicalStructureValidator())->validate($json, 'catalogue'))->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});

it('treats an empty catalogue as structurally valid without authorizing replacement', function(): void {
    $document = (new CanonicalStructureValidator())->validate('{"kind":"fm_forms.catalogue","schema_version":1,"forms":[]}', 'catalogue');

    expect($document->forms)->toBe([]);
});