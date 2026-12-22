<?php

declare(strict_types=1);

use FileMakerForms\Connections\ODataMetadata;

it('normalizes supported writable metadata without inventing choice values', function(): void {
    $metadata = (new ODataMetadata())->normalize(odataAssistantMetadataXml(), 'Incoming');

    expect(array_column($metadata->fieldMetaData, 'name'))->toBe(['Email', 'Age']);
    expect($metadata->fieldMetaData[0]->notEmpty)->toBeTrue();
    expect($metadata->fieldMetaData[0]->maxCharacters)->toBe(80);
    expect($metadata->fieldMetaData[1]->result)->toBe('number');
    expect($metadata->valueLists)->toBe([]);
});

it('rejects DTDs and unavailable table metadata', function(): void {
    expect(fn() => (new ODataMetadata())->normalize('<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]><x>&x;</x>', 'Incoming'))->toThrow(RuntimeException::class, 'ODATA_METADATA_INVALID');
    expect(fn() => (new ODataMetadata())->normalize(odataAssistantMetadataXml(), 'Missing'))->toThrow(RuntimeException::class, 'ODATA_TABLE_METADATA_UNAVAILABLE');
});