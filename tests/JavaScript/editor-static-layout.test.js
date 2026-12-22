import { it } from 'vitest';
import assert from 'node:assert/strict';
import staticBlocks from '../../contracts/v1/static-blocks.json';
import { inspectPlacement } from '../../blocks/shared/editor-placement.js';

const input = { name: 'filemaker/input', attributes: { inputKey: 'email' }, innerBlocks: [] };
const fields = [{ key: 'email', type: 'email', required: true }];

it('shares the explicit static layout policy with the public renderer', () => {
    assert.equal(new Set(staticBlocks).size, staticBlocks.length);

    for (const name of staticBlocks) {
        const result = inspectPlacement([{ name, innerBlocks: [input] }], fields);

        assert.deepEqual(result.unsupported, []);
        assert.deepEqual(result.placed, ['email']);
    }
});

for (const name of ['core/html', 'core/shortcode', 'core/embed', 'example/remote']) {
    it(`rejects unsupported content from ${name}`, () => {
        const result = inspectPlacement([{ name, innerBlocks: [input] }], fields);

        assert.deepEqual(result.unsupported, [name]);
        assert.deepEqual(result.placed, []);
        assert.deepEqual(result.missingRequired, ['email']);
    });
}