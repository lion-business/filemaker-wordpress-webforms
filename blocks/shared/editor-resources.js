import { isCanonicalUuid } from './editor-catalogue.js';

const safeError = (error) => ['EDITOR_ACCESS_DENIED', 'EDITOR_FORM_UNAVAILABLE', 'EDITOR_PAGE_TOO_LARGE', 'EDITOR_RESPONSE_INVALID', 'EDITOR_CONTEXT_INVALID'].includes(error?.code) ? error.code : 'EDITOR_LOAD_FAILED';

export function createFormResource(client) {
    const entries = new Map();
    const keyFor = (postId, id) => `${postId}:${id}`;
    const notify = (entry) => { 
        for (const listener of entry.listeners) {
            listener(entry.state);
        }
    };
    const load = async (entry, refresh) => {
        const request = ++entry.request;

        entry.state = { key: entry.key, status: 'loading', data: null, error: null };
        notify(entry);

        try {
            const data = await client.form(entry.postId, entry.id, { refresh });

            if (entries.get(entry.key) !== entry || entry.request !== request) {
                return;
            }

            entry.state = { key: entry.key, status: 'ready', data, error: null };
        } catch (error) {
            if (entries.get(entry.key) !== entry || entry.request !== request) {
                return;
            }

            entry.state = { key: entry.key, status: 'error', data: null, error: safeError(error) };
        }

        notify(entry);
    };

    return {
        subscribe(postId, id, listener) {
            if (!Number.isSafeInteger(postId) || postId < 1 || !isCanonicalUuid(id)) {
                throw new Error('EDITOR_CONTEXT_INVALID');
            }

            const key = keyFor(postId, id);
            let entry = entries.get(key);

            if (!entry) {
                entry = { key, postId, id, request: 0, listeners: new Set(), state: { key, status: 'idle', data: null, error: null } };
                entries.set(key, entry);
            }

            entry.listeners.add(listener);
            listener(entry.state);

            if (entry.state.status === 'idle') {
                void load(entry, false);
            }

            return () => {
                entry.listeners.delete(listener);

                if (entry.listeners.size === 0 && entries.get(key) === entry) {
                    entries.delete(key);
                }
            };
        },

        refresh(postId, id) {
            const entry = entries.get(keyFor(postId, id));

            return entry ? load(entry, true) : Promise.resolve();
        },
    };
}

export function createCataloguePager(client) {
    let generation = 0;
    let state = { postId: 0, perPage: 20, items: [], next_after: null, busy: false, error: null };
    const listeners = new Set();
    const emit = () => { 
        for (const listener of listeners) {
            listener(state);
        }
    };

    const load = async (after) => {
        const current = generation;
        const { postId, perPage } = state;

        state = { ...state, busy: true, error: null };
        emit();

        try {
            const page = await client.page(postId, { after, perPage });

            if (generation !== current) {
                return;
            }

            const items = new Map((after === null ? [] : state.items).map((item) => [item.id, item]));

            for (const item of page.items) {
                items.set(item.id, item);
            }

            state = { postId, perPage, items: [...items.values()], next_after: page.next_after, busy: false, error: null };
        } catch (error) {
            if (generation !== current) {
                return;
            }

            state = { ...state, busy: false, error: safeError(error) };
        }

        emit();
    };

    return {
        subscribe(listener) {
            listeners.add(listener);
            listener(state);

            return () => listeners.delete(listener);
        },

        reset(postId, perPage = 20) {
            generation++;
            state = { postId, perPage, items: [], next_after: null, busy: false, error: null };

            return load(null);
        },

        more() {
            return state.busy || state.next_after === null ? Promise.resolve() : load(state.next_after);
        },

        dispose() {
            generation++;
            listeners.clear();
        },
    };
}