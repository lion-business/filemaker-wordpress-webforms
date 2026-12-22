<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;

it('rejects ambiguous or malformed raw JSON', function(string $json, string $reason): void {
    expect(fn() => (new StrictJsonDecoder())->decode($json))->toThrow(ContractViolation::class, $reason);
})->with([
    'repeated root member' => ['{"key":1,"key":2}', 'JSON_DUPLICATE_MEMBER'],
    'repeated nested member' => ['{"fields":[{"key":1,"key":2}]}', 'JSON_DUPLICATE_MEMBER'],
    'escaped equivalent key' => ['{"key":1,"\u006bey":2}', 'JSON_DUPLICATE_MEMBER'],
    'unicode equivalent key' => ['{"é":1,"\u00e9":2}', 'JSON_DUPLICATE_MEMBER'],
    'escaped slash key' => ['{"a/b":1,"a\/b":2}', 'JSON_DUPLICATE_MEMBER'],
    'empty member repeated' => ['{"":1,"":2}', 'JSON_DUPLICATE_MEMBER'],
    'numeric member repeated' => ['{"0":1,"0":2}', 'JSON_DUPLICATE_MEMBER'],
    'trailing comma' => ['{"key":1,}', 'JSON_INVALID'],
    'trailing document' => ['{}{}', 'JSON_INVALID'],
    'empty document' => ['', 'JSON_INVALID'],
    'invalid UTF-8' => ["{\"key\":\"\xFF\"}", 'JSON_INVALID'],
    'unpaired surrogate' => ['{"key":"\uD800"}', 'JSON_INVALID'],
    'comment' => ['{/* comment */}', 'JSON_INVALID'],
    'positive infinity' => ['{"key":1e400}', 'JSON_NON_FINITE_NUMBER'],
    'negative infinity' => ['[-1e400]', 'JSON_NON_FINITE_NUMBER']
]);

it('preserves JSON types and allows repeated names in different objects', function(): void {
    $json = <<<'JSON'
    {"empty_object":{},"empty_array":[],"items":[{"key":1},{"key":2}],"text":"quote: \" comma: , brace: } slash: \\","flag":false,"nothing":null,"money":"10.00"}
    JSON;

    $document = (new StrictJsonDecoder())->decode($json);

    expect($document)->toBeInstanceOf(stdClass::class);
    expect($document->empty_object)->toBeInstanceOf(stdClass::class);
    expect($document->empty_array)->toBe([]);
    expect($document->items[1]->key)->toBe(2);
    expect($document->text)->toBe('quote: " comma: , brace: } slash: \\');
    expect($document->flag)->toBeFalse();
    expect($document->nothing)->toBeNull();
    expect($document->money)->toBe('10.00');
});

it('enforces the byte boundary before decoding', function(): void {
    $decoder = new StrictJsonDecoder();
    $json = '{}'.str_repeat(' ', StrictJsonDecoder::MAX_BYTES - 2);

    expect($decoder->decode($json))->toBeInstanceOf(stdClass::class);
    expect(fn() => $decoder->decode($json.' '))->toThrow(ContractViolation::class, 'JSON_TOO_LARGE');
    expect(fn() => $decoder->decode('{} ', 2))->toThrow(ContractViolation::class, 'JSON_TOO_LARGE');
});

it('allows 32 nested containers and rejects 33', function(): void {
    $decoder = new StrictJsonDecoder();

    expect($decoder->decode(str_repeat('[', 32).'0'.str_repeat(']', 32)))->toBeArray();
    expect(fn() => $decoder->decode(str_repeat('[', 33).'0'.str_repeat(']', 33)))->toThrow(ContractViolation::class, 'JSON_TOO_DEEP');
});

it('limits decoded string bytes rather than escaped spelling or character count', function(): void {
    $decoder = new StrictJsonDecoder();
    $value = str_repeat('é', 10000);
    $json = json_encode($value, JSON_THROW_ON_ERROR);

    expect($decoder->decode($json))->toBe($value);
    expect(fn() => $decoder->decode(json_encode($value.'é', JSON_THROW_ON_ERROR)))->toThrow(ContractViolation::class, 'JSON_STRING_TOO_LARGE');
});

it('returns a safe duplicate diagnostic and remains reusable after rejection', function(): void {
    $decoder = new StrictJsonDecoder();

    try {
        $decoder->decode('{"password=private":1,"password=private":2}');

        test()->fail('Expected duplicate rejection.');
    } catch (ContractViolation $e) {
        expect($e->details())->toBe([
            'code' => 'JSON_DUPLICATE_MEMBER',
            'path' => '',
            'offset' => 22
        ]);
        expect($e->getMessage())->not->toContain('private');
        expect($e->getPrevious())->toBeNull();
    }

    expect($decoder->decode('{"key":1}')->key)->toBe(1);
});