<?php

declare(strict_types=1);

use FileMakerForms\Connections\DataApiScriptRunner;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;

it('extracts valid catalogue JSON without modifying it', function(): void {
    $json = sourceImportJson([sourceImportDefinition()]);

    expect((new DataApiScriptRunner())->extract(dataApiScriptReply($json)))->toBe($json);
});

it('accepts a large nested catalogue without weakening its field limits', function(): void {
    $forms = [];

    for ($number = 1; $number <= 100; $number++) {
        $forms[] = sourceImportDefinition('form_'.$number, name: 'Catalogue form '.str_repeat('x', 80));
    }

    $json = sourceImportJson($forms);
    expect(strlen($json))->toBeGreaterThan(StrictJsonDecoder::MAX_STRING_BYTES);

    $result = (new DataApiScriptRunner())->extract(dataApiScriptReply($json));
    expect($result)->toBe($json);
    expect((new CanonicalCatalogueValidator())->validate($result)->forms)->toHaveCount(100);
});

it('preserves the default string limit after a larger-envelope decode', function(): void {
    $decoder = new StrictJsonDecoder();
    $text = str_repeat('x', StrictJsonDecoder::MAX_STRING_BYTES + 1);
    $json = json_encode($text, JSON_THROW_ON_ERROR);

    expect($decoder->decode($json, StrictJsonDecoder::MAX_BYTES, StrictJsonDecoder::MAX_BYTES))->toBe($text);
    expect(fn() => $decoder->decode($json))->toThrow(ContractViolation::class, 'JSON_STRING_TOO_LARGE');
});

it('rejects API and script failures independently', function(): void {
    $runner = new DataApiScriptRunner();

    expect(fn() => $runner->extract(dataApiScriptReply('{}', apiCode: '105')))->toThrow(RuntimeException::class, 'SCRIPT_IMPORT_REQUEST_FAILED');
    expect(fn() => $runner->extract(dataApiScriptReply('{}', scriptError: '3')))->toThrow(RuntimeException::class, 'SCRIPT_IMPORT_SCRIPT_FAILED');
});

it('rejects missing or incorrectly typed script results', function(): void {
    $runner = new DataApiScriptRunner();

    foreach ([null, false, 0, [], ''] as $value) {
        $reply = dataApiScriptReply('{}');
        $document = json_decode($reply['body'], false, 64, JSON_THROW_ON_ERROR);
        $document->response->scriptResult = $value;
        $reply['body'] = json_encode($document, JSON_THROW_ON_ERROR);

        expect(fn() => $runner->extract($reply))->toThrow(RuntimeException::class, 'SCRIPT_IMPORT_RESULT_INVALID');
    }
});

it('rejects duplicate response members', function(): void {
    $reply = dataApiScriptReply('{}');
    $reply['body'] = '{"response":{"scriptError":"0","scriptResult":"{}","scriptResult":"[]"},"messages":[{"code":"0"}]}';

    expect(fn() => (new DataApiScriptRunner())->extract($reply))->toThrow(RuntimeException::class, 'SCRIPT_IMPORT_RESPONSE_INVALID');
});

it('validates the returned JSON independently from the API envelope', function(): void {
    expect(fn() => (new DataApiScriptRunner())->extract(dataApiScriptReply('{')))->toThrow(ContractViolation::class, 'JSON_INVALID');
    expect(fn() => (new DataApiScriptRunner())->extract(dataApiScriptReply('{"forms":[],"forms":[]}')))->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});