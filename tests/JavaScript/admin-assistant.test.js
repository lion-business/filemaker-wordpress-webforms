import { it } from 'vitest';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');

function element() {
    return {
        hidden: false,
        value: '',
        checked: false,
        textContent: '',
        children: [],
        events: {},
        dataset: {},
        addEventListener(name, callback) {
            this.events[name] = callback;
        },
        append(child) {
            this.children.push(child);
        },
        replaceChildren() {
            this.children = [];
        },
        focus() {
            this.focused = true;
        }
    };
}

function fixture() {
    const controls = Object.fromEntries(['fields', 'review', 'title', 'rows', 'error', 'next', 'back', 'save', 'name'].map((name) => [name, element()]));

    controls.name.value = 'Contact form';

    const selectors = {
        '[data-fmforms-assistant-fields]': controls.fields,
        '[data-fmforms-assistant-review]': controls.review,
        '[data-fmforms-review-title]': controls.title,
        '[data-fmforms-review-rows]': controls.rows,
        '[data-fmforms-selection-error]': controls.error,
        '[data-fmforms-review-next]': controls.next,
        '[data-fmforms-review-back]': controls.back,
        '[data-fmforms-review-save]': controls.save,
        '[name="assistant_name"]': controls.name
    };

    const fields = ['Email', 'Message'].map((name) => {
        const values = Object.fromEntries(['field', 'label', 'type', 'include', 'required', 'default_enabled', 'default_value', 'max_length', 'choices'].map((key) => [key, element()]));

        values.field.value = name;
        values.label.value = name;
        values.type.value = 'text';
        values.include.checked = name === 'Email';

        return {
            values,
            querySelector(selector) {
                return values[selector.match(/="([^"]+)"/)[1]];
            }
        };
    });

    const form = {
        events: {},
        dataset: { yes: 'Yes', no: 'No', noDefault: 'No default' },
        valid: true,
        reportValidity() {
            return this.valid;
        },
        querySelector: (selector) => selectors[selector],
        querySelectorAll: () => fields,
        addEventListener(name, callback) {
            this.events[name] = callback;
        }
    };

    runInNewContext(source, {
        document: {
            readyState: 'complete',
            addEventListener() {},
            querySelectorAll(selector) {
                return selector === '[data-fmforms-assistant-wizard]' ? [form] : [];
            },
            createElement: () => element()
        }
    });

    return { controls, form, fields };
}

it('reviews only included fields and renders entered content as text', () => {
    const { controls, fields } = fixture();

    fields[0].values.label.value = '<img src=x onerror=alert(1)>';
    fields[0].values.default_enabled.checked = true;
    fields[0].values.default_value.value = 'contact@example.test';

    controls.next.events.click();

    assert.equal(controls.rows.children.length, 1);

    const cells = controls.rows.children[0].children;

    assert.equal(cells[0].textContent, 'Email');
    assert.equal(cells[1].textContent, '<img src=x onerror=alert(1)>');
    assert.equal(cells[4].textContent, 'contact@example.test');
    assert.equal(cells[1].children.length, 0);
    assert.equal(controls.review.hidden, false);
    assert.equal(controls.save.hidden, false);
});

it('returns to the original controls without losing edits', () => {
    const { controls, fields } = fixture();

    fields[0].values.label.value = 'Reply address';
    fields[0].values.choices.value = 'first\tFirst choice';

    controls.next.events.click();
    controls.back.events.click();

    assert.equal(controls.fields.hidden, false);
    assert.equal(controls.review.hidden, true);
    assert.equal(controls.save.hidden, true);
    assert.equal(fields[0].values.label.value, 'Reply address');
    assert.equal(fields[0].values.choices.value, 'first\tFirst choice');
});

it('blocks review when no field is included or browser validation fails', () => {
    const { controls, form, fields } = fixture();

    fields[0].values.include.checked = false;
    controls.next.events.click();

    assert.equal(controls.error.hidden, false);
    assert.equal(controls.error.focused, true);
    assert.equal(controls.save.hidden, true);

    fields[0].values.include.checked = true;
    form.valid = false;
    controls.next.events.click();

    assert.equal(controls.review.hidden, true);
    assert.equal(controls.save.hidden, true);
});

it('intercepts submission from Fields and permits submission from Review', () => {
    const { controls, form } = fixture();
    let prevented = 0;
    const event = { preventDefault: () => { prevented++; } };

    form.events.submit(event);

    assert.equal(prevented, 1);
    assert.equal(controls.review.hidden, false);

    form.events.submit(event);

    assert.equal(prevented, 1);
});