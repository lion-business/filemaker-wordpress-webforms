<?php
declare(strict_types=1);

use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Json\JsonDefinitionTester;

it('validates its own copyable catalogue example', function(): void {
    $tester = new JsonDefinitionTester();

    expect($tester->validate($tester->example()))->toBe([
        'valid' => true,
        'forms' => 1,
        'fields' => 1,
        'error' => null
    ]);
});

it('reports real syntax structural and semantic errors consistently', function(string $json, string $code): void {
    $result = (new JsonDefinitionTester())->validate($json);

    expect($result['valid'])->toBeFalse();
    expect($result['forms'])->toBe(0);
    expect($result['error']['code'])->toBe($code);
})->with([
    ['{', 'JSON_INVALID'],
    ['{"kind":"fm_forms.catalogue","kind":"fm_forms.catalogue","schema_version":1,"forms":[]}', 'JSON_DUPLICATE_MEMBER'],
    ['{"kind":"fm_forms.catalogue","schema_version":2,"forms":[]}', 'CONTRACT_VERSION_UNSUPPORTED']
]);

it('counts multiple forms and never returns the submitted definition', function(): void {
    $result = (new JsonDefinitionTester())->validate(sourceImportJson([sourceImportDefinition('one'), sourceImportDefinition('two')]));

    expect($result)->toBe([
        'valid' => true,
        'forms' => 2,
        'fields' => 2,
        'error' => null
    ]);

    expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('one', 'two', 'Email');
});

it('bounds the input before invoking validation', function(): void {
    $calls = 0;
    $tester = new JsonDefinitionTester(function(string $json) use(&$calls): stdClass {
        $calls++;
        throw new RuntimeException('Should not run.');
    });

    $result = $tester->validate(str_repeat('x', StrictJsonDecoder::MAX_BYTES + 1));

    expect($result['error']['code'])->toBe('JSON_TOO_LARGE');
    expect($calls)->toBe(0);
});

it('does not disclose internal exception messages', function(): void {
    $tester = new JsonDefinitionTester(function(string $json): stdClass {
        throw new RuntimeException('password=private internal-server');
    });

    expect($tester->validate('{}'))->toBe([
        'valid' => false,
        'forms' => 0,
        'fields' => 0,
        'error' => [
            'code' => 'VALIDATOR_UNAVAILABLE',
            'path' => '',
            'offset' => null
        ]
    ]);
});

it('accepts an empty script catalogue with zero forms', function(): void {
    $result = (new JsonDefinitionTester())->validate('{"kind":"fm_forms.catalogue","schema_version":1,"forms":[]}');

    expect($result['valid'])->toBeTrue();
    expect($result['forms'])->toBe(0);
    expect($result['error'])->toBeNull();
});