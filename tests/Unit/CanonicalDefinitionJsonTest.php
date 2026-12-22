<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalDefinitionJson;

it('ignores object property ordering recursively', function(): void {
    $a = json_decode('{"name":{"fr_FR":"A","en_US":"B"},"fields":[]}');
    $b = json_decode('{"fields":[],"name":{"en_US":"B","fr_FR":"A"}}');

    expect(CanonicalDefinitionJson::encode($a))->toBe(CanonicalDefinitionJson::encode($b));
});

it('preserves list order and the difference between arrays and objects', function(): void {
    expect(CanonicalDefinitionJson::encode(json_decode('{"x":[1,2]}')))->not->toBe(CanonicalDefinitionJson::encode(json_decode('{"x":[2,1]}')));
    expect(CanonicalDefinitionJson::encode(json_decode('{"x":[]}')))->not->toBe(CanonicalDefinitionJson::encode(json_decode('{"x":{}}')));
});

it('preserves currency strings and numeric versus string types', function(): void {
    $json = CanonicalDefinitionJson::encode(json_decode('{"money":"10.00","number":10}'));

    expect($json)->toBe('{"money":"10.00","number":10}');
});

it('compares equivalent JSON numbers consistently', function(): void {
    expect(CanonicalDefinitionJson::encode(json_decode('{"x":1.0,"y":-0.0}')))->toBe(CanonicalDefinitionJson::encode(json_decode('{"x":1,"y":0}')));
});