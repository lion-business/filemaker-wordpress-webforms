import { it } from 'vitest';
import assert from 'node:assert/strict';
import { inspectPlacement } from '../../blocks/shared/editor-placement.js';

for (const name of ['core/block', 'core/template-part', 'core/post-content', 'core/query']) {
    it(`does not count inputs from unresolved provider ${name}`, () => {
        const result = inspectPlacement([
            {
                name,
                innerBlocks: [{ name: 'filemaker/input', attributes: { inputKey: 'email' }, innerBlocks: [] }]
            },
        ], [{
            key: 'email',
            type: 'email',
            required: true
        }]);

        assert.deepEqual(result.unsupported, [name]);
        assert.deepEqual(result.placed, []);
        assert.deepEqual(result.missingRequired, ['email']);
    });
}