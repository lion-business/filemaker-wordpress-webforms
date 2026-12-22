<?php
declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\PublicSubmissionParser;

it('parses HTML values exactly once while preserving text and checkbox arrays', function(): void {
    $body = submissionFormBody(['values[text]=a+b%2Bc%2520', 'values[choices][]=a', 'values[choices][]=b']);
    $request = (new PublicSubmissionParser())->parse($body, 'application/x-www-form-urlencoded; charset=UTF-8');

    expect($request->encoding)->toBe('html');
    expect($request->values->text)->toBe('a b+c%20');
    expect($request->values->choices)->toBe(['a', 'b']);
    expect($request->requestId)->toBe('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
});

it('rejects ambiguous HTML parameter shapes', function(array $pairs, string $reason): void {
    expect(fn() => (new PublicSubmissionParser())->parse(submissionFormBody($pairs), 'application/x-www-form-urlencoded'))->toThrow(ContractViolation::class, $reason);
})->with([
    [['values[email]=a', 'values[email]=b'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['values[email]=a', 'values[email][]=b'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['values[email][]=a', 'values[email]=b'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['values[choices][]=a', 'values[choices][]=a'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['_wpnonce=another'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['%5Fwpnonce=another'], 'REQUEST_MULTIPLICITY_INVALID'],
    [['values[first.name]=a'], 'REQUEST_FIELD_KEY_INVALID'],
    [['values[first+name]=a'], 'REQUEST_FIELD_KEY_INVALID'],
    [['values[choices][0]=a'], 'REQUEST_FIELD_KEY_INVALID'],
    [['values[x][nested]=a'], 'REQUEST_FIELD_KEY_INVALID'],
    [['values[fm_target]=a'], 'REQUEST_FIELD_KEY_INVALID'],
    [['layout=private'], 'REQUEST_FIELD_KEY_INVALID'],
    [['values[text]=%ZZ'], 'REQUEST_ENCODING_INVALID'],
    [['values[text]=%FF'], 'REQUEST_TEXT_INVALID'],
    [['values[text]=%00'], 'REQUEST_TEXT_INVALID']
]);

it('keeps JSON numeric types and rejects duplicate JSON members', function(): void {
    $parser = new PublicSubmissionParser();
    $json = json_encode(submissionTestDocument((object) ['number' => 1, 'money' => '10.00', 'optional' => null]), JSON_THROW_ON_ERROR);
    $request = $parser->parse($json, 'application/json');

    expect($request->values->number)->toBe(1);
    expect($request->values->money)->toBe('10.00');
    expect($request->values->optional)->toBeNull();

    $duplicate = str_replace('"number":1', '"number":1,"number":2', $json);

    expect(fn() => $parser->parse($duplicate, 'application/json'))->toThrow(ContractViolation::class, 'JSON_DUPLICATE_MEMBER');
});

it('rejects unsupported JSON value shapes', function(mixed $value, string $reason): void {
    $document = submissionTestDocument((object) ['field' => $value]);

    expect(fn() => (new PublicSubmissionParser())->parse(json_encode($document, JSON_THROW_ON_ERROR), 'application/json'))->toThrow(ContractViolation::class, $reason);
})->with([
    [true, 'REQUEST_VALUE_TYPE_INVALID'],
    [(object) ['nested' => 'value'], 'REQUEST_VALUE_TYPE_INVALID'],
    [[1], 'REQUEST_ARRAY_INVALID'],
    [['a', 'a'], 'REQUEST_ARRAY_INVALID'],
    [[str_repeat('a', 256)], 'REQUEST_ARRAY_INVALID'],
    ["private\0value", 'REQUEST_TEXT_INVALID']
]);

it('rejects forged metadata shapes or a filled honeypot', function(string $property, mixed $value, string $reason): void {
    $document = submissionTestDocument(new stdClass());
    $document->{$property} = $value;

    expect(fn() => (new PublicSubmissionParser())->parse(json_encode($document, JSON_THROW_ON_ERROR), 'application/json'))->toThrow(ContractViolation::class, $reason);
})->with([
    ['action', 'other_action', 'REQUEST_METADATA_INVALID'],
    ['fm_request_id', 'not-a-uuid', 'REQUEST_METADATA_INVALID'],
    ['fm_context', '', 'REQUEST_METADATA_INVALID'],
    ['_wpnonce', [], 'REQUEST_METADATA_INVALID'],
    ['fm_honeypot', 'bot', 'REQUEST_REJECTED'],
    ['layout', 'private', 'REQUEST_SHAPE_INVALID'],
    ['values', [], 'REQUEST_SHAPE_INVALID'],
    ['_wpnonce', str_repeat('x', 129), 'REQUEST_METADATA_INVALID'],
    ['fm_context', str_repeat('x', 4097), 'REQUEST_METADATA_INVALID']
]);

it('bounds the stream read and raw body size', function(): void {
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, str_repeat('x', PublicSubmissionParser::MAX_BYTES + 100));
    rewind($stream);

    $parser = new PublicSubmissionParser();

    try {
        expect(fn() => $parser->read($stream))->toThrow(ContractViolation::class, 'REQUEST_TOO_LARGE');
        expect(ftell($stream))->toBe(PublicSubmissionParser::MAX_BYTES + 1);
    } finally {
        fclose($stream);
    }

    expect(fn() => $parser->parse(str_repeat('x', PublicSubmissionParser::MAX_BYTES + 1), 'application/json'))->toThrow(ContractViolation::class, 'REQUEST_TOO_LARGE');
});

it('rejects unsupported request media', function(string $media): void {
    expect(fn() => (new PublicSubmissionParser())->parse('{}', $media))->toThrow(ContractViolation::class, 'REQUEST_MEDIA_UNSUPPORTED');
})->with(['multipart/form-data; boundary=test', 'text/plain', 'application/json; charset=utf-16', "application/json\r\n"]);

it('rejects more than 200 value keys', function(): void {
    $values = new stdClass();

    for ($i = 0; $i < 201; $i++) {
        $values->{'field_'.$i} = '';
    }

    expect(fn() => parsedSubmissionValues($values))->toThrow(ContractViolation::class, 'REQUEST_FIELD_LIMIT');
});

it('bounds raw pair and checkbox element counts', function(): void {
    $parser = new PublicSubmissionParser();

    expect(fn() => $parser->parse(implode('&', array_fill(0, 20006, 'x=')), 'application/x-www-form-urlencoded'))->toThrow(ContractViolation::class, 'REQUEST_PAIR_LIMIT');

    $pairs = [];

    for ($i = 0; $i < 101; $i++) {
        $pairs[] = 'values[choices][]='.$i;
    }

    expect(fn() => $parser->parse(submissionFormBody($pairs), 'application/x-www-form-urlencoded'))->toThrow(ContractViolation::class, 'REQUEST_MULTIPLICITY_INVALID');
});