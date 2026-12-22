<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalPlacementValidator;
use FileMakerForms\Presentation\SavedPlacementIndex;

it('binds stable placement identifiers to site page content and block path', function(): void {
    $index = new SavedPlacementIndex(str_repeat('k', 32));
    $block = placementTestBlock([placementTestInput()]);
    $blocks = [$block, $block];
    $original = $blocks;
    $digest = hash('sha256', 'saved');
    $result = $index->build($blocks, 1, 10, $digest);
    $ids = array_keys($result['placements']);

    expect($ids)->toHaveCount(2);
    expect($ids[0])->not->toBe($ids[1]);

    foreach ($ids as $id) {
        expect(CanonicalFormRecord::isUuid($id))->toBeTrue();
    }

    expect($index->build($blocks, 1, 10, $digest))->toBe($result);
    expect($blocks)->toBe($original);

    foreach ([[2, 10, $digest], [1, 11, $digest], [1, 10, hash('sha256', 'edited')]] as [$site, $page, $hash]) {
        expect(array_keys($index->build($blocks, $site, $page, $hash)['placements']))->not->toBe($ids);
    }

    $other = new SavedPlacementIndex(str_repeat('x', 32));

    expect(array_keys($other->build($blocks, 1, 10, $digest)['placements']))->not->toBe($ids);
});

it('overwrites authored markers and never indexes nested or provider-owned forms', function(): void {
    $forged = placementTestBlock([placementTestInput()], [SavedPlacementIndex::MARKER => 'forged']);
    $root = placementTestBlock([$forged]);
    $provider = ['blockName' => 'core/query', 'innerBlocks' => [$forged]];
    $result = (new SavedPlacementIndex(str_repeat('k', 32)))->build([$root, $provider], 1, 10, hash('sha256', 'saved'));

    expect($result['placements'])->toHaveCount(1);
    expect($result['blocks'][0]['attrs'][SavedPlacementIndex::MARKER])->not->toBe('forged');
    expect($result['blocks'][0]['innerBlocks'][0]['attrs'])->not->toHaveKey(SavedPlacementIndex::MARKER);
    expect($result['blocks'][1]['innerBlocks'][0]['attrs'])->not->toHaveKey(SavedPlacementIndex::MARKER);
});

it('bounds placement count and traversal before catalogue reads', function(): void {
    $index = new SavedPlacementIndex(str_repeat('k', 32));
    $digest = hash('sha256', 'saved');
    $block = placementTestBlock([placementTestInput()]);

    expect($index->build(array_fill(0, 20, $block), 1, 10, $digest)['placements'])->toHaveCount(20);

    expect(fn() => $index->build(array_fill(0, 21, $block), 1, 10, $digest))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_TOO_LARGE');
    expect(fn() => $index->build(array_fill(0, 2001, ['blockName' => 'core/paragraph']), 1, 10, $digest))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_TOO_LARGE');

    $deep = [$block];

    for ($i = 0; $i < 66; $i++) {
        $deep = [['blockName' => 'core/group', 'innerBlocks' => $deep]];
    }

    expect(fn() => $index->build($deep, 1, 10, $digest))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_TOO_LARGE');
    expect(fn() => $index->build([4 => $block], 1, 10, $digest))->toThrow(ContractViolation::class, 'PLACEMENT_STRUCTURE_INVALID');
});

it('requires an explicitly supported static layout block', function(string $name): void {
    $block = placementTestBlock([placementTestInput(), ['blockName' => $name, 'innerBlocks' => []]]);

    expect(fn() => (new CanonicalPlacementValidator())->validate(editorProjectionRecord(state: 'active'), $block))->toThrow(ContractViolation::class, 'PLACEMENT_BLOCK_UNSUPPORTED');
})->with(['core/html', 'core/shortcode', 'core/embed', 'example/remote']);