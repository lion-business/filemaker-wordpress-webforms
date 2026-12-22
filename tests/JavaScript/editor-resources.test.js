import { describe, it } from 'vitest';
import assert from 'node:assert/strict';
import { createCataloguePager, createFormResource } from '../../blocks/shared/editor-resources.js';

const id = 'b0000000-0000-4000-8000-000000000001';
const deferred = () => {
    let resolve;
    let reject;

    const promise = new Promise((yes, no) => {
        resolve = yes;
        reject = no;
    });

    return { promise, resolve, reject };
};

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('shared form resource', () => {
    it('loads once for a parent and multiple inputs then refreshes all subscribers', async () => {
        let calls = 0;

        const resource = createFormResource({ form: async () => ({ revision: ++calls }) });
        const a = [];
        const b = [];
        const stopA = resource.subscribe(42, id, (value) => a.push(value));
        const stopB = resource.subscribe(42, id, (value) => b.push(value));

        await tick();

        assert.equal(calls, 1);
        assert.equal(a.at(-1).data.revision, 1);
        assert.equal(b.at(-1).data.revision, 1);

        await resource.refresh(42, id);

        assert.equal(calls, 2);
        assert.equal(a.at(-1).data.revision, 2);
        assert.equal(b.at(-1).data.revision, 2);

        stopA();
        stopB();
    });

    it('ignores stale responses after refresh', async () => {
        const old = deferred();
        const fresh = deferred();
        let calls = 0;
        const resource = createFormResource({ form: () => ++calls === 1 ? old.promise : fresh.promise });
        const states = [];
        const stop = resource.subscribe(42, id, (value) => states.push(value));
        const refresh = resource.refresh(42, id);

        fresh.resolve({ revision: 2 });
        await refresh;

        old.resolve({ revision: 1 });
        await tick();

        assert.equal(states.at(-1).data.revision, 2);
        stop();
    });

    it('ignores responses from a released subscription even if its key is reused', async () => {
        const old = deferred();
        let calls = 0;
        const resource = createFormResource({ form: () => ++calls === 1 ? old.promise : Promise.resolve({ revision: 2 }) });
        const a = [];
        const b = [];
        const stopA = resource.subscribe(42, id, (value) => a.push(value));
        stopA();

        const count = a.length;
        const stopB = resource.subscribe(42, id, (value) => b.push(value));

        await tick();
        old.resolve({ revision: 1 });
        await tick();

        assert.equal(a.length, count);
        assert.equal(b.at(-1).data.revision, 2);

        stopB();
    });

    it('does not share resources across post IDs or remove remaining subscribers', async () => {
        let calls = 0;
        const resource = createFormResource({
            form: async (postId) => {
                calls++;

                return { postId };
            },
        });

        const states = [];
        const a = resource.subscribe(42, id, () => {});
        const b = resource.subscribe(42, id, (value) => states.push(value));
        const c = resource.subscribe(43, id, () => {});

        await tick();
        assert.equal(calls, 2);

        a();
        await resource.refresh(42, id);

        assert.equal(states.at(-1).data.postId, 42);
        assert.equal(calls, 3);

        b();
        c();
    });

    it('clears stale visible data on refresh failure and exposes only a stable error', async () => {
        let fail = false;
        const resource = createFormResource({
            form: async () => {
                if (fail) {
                    throw { message: 'password=private', code: 'private-message' };
                }

                return { revision: 1 };
            }
        });

        const states = [];
        const stop = resource.subscribe(42, id, (value) => states.push(value));

        await tick();
        fail = true;

        await resource.refresh(42, id);

        assert.equal(states.at(-1).status, 'error');
        assert.equal(states.at(-1).data, null);
        assert.equal(states.at(-1).error, 'EDITOR_LOAD_FAILED');

        stop();
    });
});

describe('catalogue pagination resource', () => {
    it('ignores an older page after changing post context', async () => {
        const old = deferred();
        const pager = createCataloguePager({
            page: (postId) => postId === 42 ? old.promise : Promise.resolve({ items: [{ id: 'new' }], next_after: null })
        });

        const states = [];
        pager.subscribe((value) => states.push(value));

        const a = pager.reset(42);
        await pager.reset(43);

        old.resolve({ items: [{ id: 'old' }], next_after: null });
        await a;

        assert.equal(states.at(-1).postId, 43);
        assert.deepEqual(states.at(-1).items, [{ id: 'new' }]);

        pager.dispose();
    });

    it('appends pages once while a load-more request is pending', async () => {
        const pending = deferred();
        let calls = 0;

        const pager = createCataloguePager({ page: async () => ++calls === 1 ? { items: [{ id: 'a' }], next_after: 'a' } : pending.promise });
        const states = [];
        pager.subscribe((value) => states.push(value));

        await pager.reset(42);

        const more = pager.more();
        await pager.more();

        assert.equal(calls, 2);

        pending.resolve({ items: [{ id: 'b' }], next_after: null });
        await more;

        assert.deepEqual(states.at(-1).items.map((item) => item.id), ['a', 'b']);

        pager.dispose();
    });

    it('retains previous items after a pagination error and permits retry', async () => {
        let calls = 0;
        const pager = createCataloguePager({
            page: async () => {
                calls++;

                if (calls === 1) {
                    return { items: [{ id: 'a' }], next_after: 'a' };
                }

                if (calls === 2) {
                    throw new Error('private details');
                }

                return { items: [{ id: 'b' }], next_after: null };
            }
        });

        const states = [];
        pager.subscribe((value) => states.push(value));

        await pager.reset(42);
        await pager.more();

        assert.equal(states.at(-1).items.length, 1);
        assert.equal(states.at(-1).error, 'EDITOR_LOAD_FAILED');

        await pager.more();
        assert.equal(states.at(-1).items.length, 2);

        pager.dispose();
    });

    it('resets the cursor and requests the chosen smaller page size', async () => {
        const calls = [];
        const pager = createCataloguePager({
            page: async (postId, query) => {
                calls.push(query);

                return { items: [], next_after: null };
            }
        });

        await pager.reset(42, 20);
        await pager.reset(42, 1);

        assert.deepEqual(calls, [{ after: null, perPage: 20 }, { after: null, perPage: 1 }]);

        pager.dispose();
    });
});