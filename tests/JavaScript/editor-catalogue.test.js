import { describe, it } from 'vitest';
import assert from 'node:assert/strict';
import { createEditorCatalogueClient, isCanonicalUuid } from '../../blocks/shared/editor-catalogue.js';
import { fieldsToInsert, formReference, inspectPlacement } from '../../blocks/shared/editor-placement.js';

const uuid = (n) => `b0000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const summary = (n = 1) => ({ id: uuid(n), key: `form_${n}`, revision: 1, state: 'draft', name: 'Contact', description: '', locale: 'en_US', default_locale: 'en_US' });
const field = (key = 'email', required = true) => ({ key, type: 'email', label: 'Email', required });
const detail = (n = 1) => ({ ...summary(n), fields: [field()] });
const block = (key) => ({ name: 'filemaker/input', attributes: { inputKey: key }, innerBlocks: [] });
const deferred = () => {
    let resolve;
    let reject;

    const promise = new Promise((yes, no) => {
        resolve = yes;
        reject = no;
    });

    return { promise, resolve, reject };
};
const code = (expected) => (error) => {
    assert.equal(error.code, expected);
    assert.equal(error.message, expected);

    return true;
};

describe('canonical editor client', () => {
    it('builds a fixed editor route with post scope and cursor parameters', async () => {
        const calls = [];
        const client = createEditorCatalogueClient(async (request) => {
            calls.push(request);

            return { items: [summary(2)], next_after: uuid(2) };
        });
        const page = await client.page(42, { after: uuid(1), perPage: 2, });

        assert.equal(page.items[0].id, uuid(2));
        assert.equal(calls[0].method, 'GET');

        const url = new URL(calls[0].path, 'https://example.test');

        assert.equal(url.pathname, '/filemaker-forms/v1/editor/forms');
        assert.equal(url.searchParams.get('post_id'), '42');
        assert.equal(url.searchParams.get('after'), uuid(1));
        assert.equal(url.searchParams.get('per_page'), '2');
    });

    it('shares concurrent detail reads and returns independent data to consumers', async () => {
        const pending = deferred();
        let calls = 0;

        const client = createEditorCatalogueClient(() => {
            calls++;

            return pending.promise;
        });

        const a = client.form(42, uuid(1));
        const b = client.form(42, uuid(1));

        assert.equal(calls, 1);

        pending.resolve(detail());

        const first = await a;
        const second = await b;

        first.fields[0].label = 'Changed';

        assert.equal(second.fields[0].label, 'Email');
        assert.equal((await client.form(42, uuid(1))).fields[0].label, 'Email');
        assert.equal(calls, 1);
    });

    it('does not share cached definitions across post contexts', async () => {
        let calls = 0;

        const client = createEditorCatalogueClient(async () => {
            calls++;

            return detail();
        });

        await client.form(42, uuid(1));
        await client.form(43, uuid(1));

        assert.equal(calls, 2);
    });

    it('expires cached data at sixty seconds and supports explicit clearing', async () => {
        let now = 0;
        let calls = 0;

        const client = createEditorCatalogueClient(async () => {
            calls++;

            return detail();
        }, { now: () => now });

        await client.form(42, uuid(1));
        now = 59999;
        await client.form(42, uuid(1));

        assert.equal(calls, 1);

        now = 60000;
        await client.form(42, uuid(1));

        assert.equal(calls, 2);

        client.clear();
        await client.form(42, uuid(1));

        assert.equal(calls, 3);
    });

    it('does not let an older response replace a refreshed cache entry', async () => {
        const old = deferred();
        const fresh = deferred();
        let calls = 0;
        const client = createEditorCatalogueClient(() => ++calls === 1 ? old.promise : fresh.promise);
        const a = client.form(42, uuid(1));
        const b = client.form(42, uuid(1), { refresh: true });

        fresh.resolve({ ...detail(), revision: 2 });

        assert.equal((await b).revision, 2);

        old.resolve(detail());
        await a;

        assert.equal((await client.form(42, uuid(1))).revision, 2);
        assert.equal(calls, 2);
    });

    it('evicts failed requests and does not expose server exception messages', async () => {
        let calls = 0;

        const client = createEditorCatalogueClient(async () => {
            if (++calls === 1) {
                throw { message: 'password=private /internal/server', data: { status: 503 } };
            }

            return detail();
        });

        await assert.rejects(client.form(42, uuid(1)), code('EDITOR_LOAD_FAILED'));

        assert.equal((await client.form(42, uuid(1))).id, uuid(1));
        assert.equal(calls, 2);
    });

    it('bounds the cache to twenty entries', async () => {
        let calls = 0;

        const client = createEditorCatalogueClient(async ({ path }) => {
            calls++;

            const match = path.match(/\/editor\/forms\/([^?]+)/);

            return { ...detail(), id: match[1] };
        });

        for (let i = 1; i <= 21; i++) {
            await client.form(42, uuid(i));
        }

        await client.form(42, uuid(1));

        assert.equal(calls, 22);
    });

    it('preserves exact currency defaults and strips unknown configuration properties', async () => {
        const client = createEditorCatalogueClient(async () => ({
            ...detail(),
            source_id: 'private-source',
            password: 'private-credential',
            fields: [{
                key: 'amount',
                type: 'currency',
                label: 'Amount',
                required: false,
                default: '10.00',
                validation: {
                    min: '0.00',
                    step: '0.01',
                    connection: 'private-target'
                },
                script: 'private-script'
            }]
        }));

        const result = await client.form(42, uuid(1));

        assert.equal(result.fields[0].default, '10.00');
        assert.deepEqual(result.fields[0].validation, { min: '0.00', step: '0.01' });
        assert.equal(JSON.stringify(result).includes('private-'), false);
    });

    for (const [status, expected] of [[401, 'EDITOR_ACCESS_DENIED'], [403, 'EDITOR_ACCESS_DENIED'], [404, 'EDITOR_FORM_UNAVAILABLE'], [413, 'EDITOR_PAGE_TOO_LARGE']]) {
        it(`maps HTTP ${status} to a stable client error`, async () => {
            const client = createEditorCatalogueClient(async () => { throw { data: { status } }; });

            await assert.rejects(client.form(42, uuid(1)), code(expected));
        });
    }

    it('clears cached definitions after an authorization failure', async () => {
        let calls = 0;
        let denied = false;

        const client = createEditorCatalogueClient(async () => {
            calls++;

            if (denied) {
                throw { data: { status: 403 } };
            }

            return detail();
        });

        await client.form(42, uuid(1));
        denied = true;

        await assert.rejects(client.page(42), code('EDITOR_ACCESS_DENIED'));

        denied = false;
        await client.form(42, uuid(1));

        assert.equal(calls, 3);
    });

    it('rejects malformed contexts and UUIDs before making a request', async () => {
        let calls = 0;
        const client = createEditorCatalogueClient(async () => {
            calls++;

            return detail();
        });

        await assert.rejects(client.form('42', uuid(1)), code('EDITOR_CONTEXT_INVALID'));
        await assert.rejects(client.form(42, 123), code('EDITOR_FORM_ID_INVALID'));
        await assert.rejects(client.page(42, { after: '../private' }), code('EDITOR_QUERY_INVALID'));
        await assert.rejects(client.page(42, { perPage: 21 }), code('EDITOR_QUERY_INVALID'));

        assert.equal(calls, 0);
    });

    for (const [name, response] of [
        ['different identity', { ...detail(), id: uuid(2) }], 
        ['missing fields', summary()], 
        ['hidden field', { ...detail(), fields: [{ ...field(), type: 'hidden', default: 'private' }] }],
        ['password default', { ...detail(), fields: [{ ...field(), type: 'password', default: 'private' }] }],
        ['duplicate fields', { ...detail(), fields: [field(), field()] }],
    ]) {
        it(`rejects a detail response with ${name}`, async () => {
            const client = createEditorCatalogueClient(async () => response);

            await assert.rejects(client.form(42, uuid(1)), code('EDITOR_RESPONSE_INVALID'));
        });
    }

    for (const response of [{ items: [summary(), summary()], next_after: null }, { items: [summary(2), summary(1)], next_after: null }, { items: [], next_after: uuid(1) }, { items: [summary(2)], next_after: uuid(1) }]) {
        it('rejects duplicate unordered or nonadvancing pagination', async () => {
            const client = createEditorCatalogueClient(async () => response);

            await assert.rejects(client.page(42, { after: uuid(1) }), code('EDITOR_RESPONSE_INVALID'));
        });
    }
});

describe('canonical block references and placement checks', () => {
    it('preserves numeric legacy references and treats canonical identity separately', () => {
        assert.deepEqual(formReference({ formId: 12 }), { mode: 'legacy', id: 12 });
        assert.deepEqual(formReference({ canonicalFormId: uuid(1), formId: 12 }), { mode: 'canonical', id: uuid(1) });
        assert.deepEqual(formReference({ canonicalFormId: 'invalid', formId: 12 }), { mode: 'invalid', id: null });
        assert.deepEqual(formReference(), { mode: 'none', id: null });
        assert.equal(isCanonicalUuid(12), false);
    });

    it('finds required duplicate unknown and unassigned fields without changing blocks', () => {
        const blocks = [{ name: 'core/group', innerBlocks: [block('email'), block('email'), block('removed'), block('')] }];
        const original = JSON.stringify(blocks);
        const result = inspectPlacement(blocks, [field(), field('phone'), { ...field('campaign'), type: 'hidden' }]);

        assert.deepEqual(result, {
            placed: ['email', 'removed'],
            missingRequired: ['phone'],
            unknown: ['removed'],
            duplicates: ['email'],
            nestedForms: 0,
            unassigned: 1,
            unsupported: [],
        });

        assert.equal(JSON.stringify(blocks), original);
    });

    it('does not count a nested form input as belonging to its parent', () => {
        const blocks = [{ name: 'filemaker/form', innerBlocks: [block('email')] }];
        const result = inspectPlacement(blocks, [field()]);

        assert.equal(result.nestedForms, 1);
        assert.deepEqual(result.placed, []);
        assert.deepEqual(result.missingRequired, ['email']);
    });

    it('inserts only missing visible fields in definition order', () => {
        const fields = [field('phone'), { ...field('campaign'), type: 'hidden' }, field('email')];

        assert.deepEqual(fieldsToInsert([block('email')], fields), ['phone']);
        assert.deepEqual(fieldsToInsert([block('email'), block('phone')], fields), []);
    });

    it('rejects malformed excessively deep or oversized block trees', () => {
        assert.throws(() => inspectPlacement(null, []), /EDITOR_PLACEMENT_INVALID/);
        assert.throws(() => inspectPlacement(Array.from({ length: 2001 }, () => block('email')), []), /EDITOR_PLACEMENT_INVALID/);

        let tree = [block('email')];

        for (let i = 0; i < 34; i++) {
            tree = [{ name: 'core/group', innerBlocks: tree }];
        }

        assert.throws(() => inspectPlacement(tree, [field()]), /EDITOR_PLACEMENT_INVALID/);

        let allowed = [block('email')];

        for (let i = 0; i < 32; i++) {
            allowed = [{ name: 'core/group', innerBlocks: allowed }];
        }

        assert.deepEqual(inspectPlacement(allowed, [field()]).missingRequired, []);
    });
});