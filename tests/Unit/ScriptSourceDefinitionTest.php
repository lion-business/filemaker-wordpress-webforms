<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\ScriptSourceDefinition;

it('round trips an OData script definition without a layout', function(): void {
    $definition = new ScriptSourceDefinition('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'Forms', '', 'SyncForms', '{"locale":"fr_CH"}', 'canonical', null);
    $definition->assertForConnector('odata');
    $restored = ScriptSourceDefinition::fromJson($definition->toJson(), 'canonical', null);

    expect($restored)->toEqual($definition);
    expect($restored->layout)->toBe('');

    $restored->assertForConnector('odata');
});

it('requires a layout when the actual connector is Data API', function(): void {
    $definition = new ScriptSourceDefinition('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'Forms', '', 'SyncForms', null, 'canonical', null);

    expect(fn() => $definition->assertForConnector('data_api'))->toThrow(InvalidArgumentException::class, 'SCRIPT_SOURCE_LAYOUT_REQUIRED');
});

it('rejects incompatible OData script settings', function(string $layout, string $script, string $format, ?string $locale): void {
    $definition = new ScriptSourceDefinition('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'Forms', $layout, $script, null, $format, $locale);

    expect(fn() => $definition->assertForConnector('odata'))->toThrow(InvalidArgumentException::class, 'ODATA_SCRIPT_CONFIGURATION_INVALID');
})->with([['API', 'SyncForms', 'canonical', null], ['', 'Generate Catalogue', 'canonical', null], ['', '1SyncForms', 'canonical', null], ['', 'SyncForms', 'legacy', 'fr_FR']]);