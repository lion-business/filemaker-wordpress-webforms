import { it } from 'vitest';
import assert from 'node:assert/strict';
import { effectiveInput } from '../../blocks/shared/placement-input.js';

const source = { type: 'select', default: 'a', options: [{ value: 'a' }, { value: 'b' }] };

it('converts a scalar choice default when switching to checkboxes', () => {
    const result = effectiveInput(source, { inputType: 'checkbox' });

    assert.deepEqual(result.field.default, ['a']);
    assert.equal(source.type, 'select');
    assert.equal(source.default, 'a');
});

it('replaces or clears placement defaults independently', () => {
    assert.equal(effectiveInput(source, { defaultMode: 'replace', defaultValue: 'b' }).field.default, 'b');
    assert.equal(Object.hasOwn(effectiveInput(source, { defaultMode: 'clear' }).field, 'default'), false);
});

it('flags obsolete choices and ambiguous single-selection defaults', () => {
    assert.equal(effectiveInput(source, { defaultMode: 'replace', defaultValue: 'missing' }).staleDefault, true);
    assert.equal(effectiveInput({ ...source, type: 'checkbox', default: ['a', 'b'] }, { inputType: 'radio' }).staleDefault, true);
});

it('preserves checkbox values and numeric zero', () => {
    assert.deepEqual(effectiveInput(source, { inputType: 'checkbox', defaultMode: 'replace', defaultValue: 'a\r\nb' }).field.default, ['a', 'b']);
    assert.equal(effectiveInput({ type: 'number' }, { defaultMode: 'replace', defaultValue: '0' }).field.default, 0);
});