const ROOT = '/filemaker-forms/v1/editor/forms';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const TYPES = new Set(['text', 'email', 'phone', 'url', 'textarea', 'select', 'radio', 'checkbox', 'number', 'currency', 'date', 'datetime', 'time', 'password']);
const has = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
const object = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const clone = (value) => JSON.parse(JSON.stringify(value));

export class EditorCatalogueError extends Error {
    constructor(code) {
        super(code);
        this.name = 'EditorCatalogueError';
        this.code = code;
    }
}

export function isCanonicalUuid(value) {
    return typeof value === 'string' && UUID.test(value);
}

function requireValue(condition, code = 'EDITOR_RESPONSE_INVALID') {
    if (!condition) {
        throw new EditorCatalogueError(code);
    }
}

function summary(value) {
    requireValue(object(value) && isCanonicalUuid(value.id));
    requireValue(typeof value.key === 'string' && Number.isSafeInteger(value.revision) && value.revision > 0);
    requireValue(['draft', 'active', 'disabled'].includes(value.state));

    for (const key of ['name', 'description', 'locale', 'default_locale']) {
        requireValue(typeof value[key] === 'string');
    }

    const result = Object.fromEntries(['id', 'key', 'revision', 'state', 'name', 'description', 'locale', 'default_locale'].map((key) => [key, value[key]]));

    if (has(value, 'submission_available')) {
        requireValue(typeof value.submission_available === 'boolean' && typeof value.submission_reason === 'string');

        result.submission_available = value.submission_available;
        result.submission_reason = value.submission_reason;
    }

    return result;
}

function field(value) {
    requireValue(object(value) && typeof value.key === 'string' && TYPES.has(value.type));
    requireValue(typeof value.label === 'string' && typeof value.required === 'boolean');

    const result = { key: value.key, type: value.type, label: value.label, required: value.required};

    for (const key of ['help', 'placeholder']) {
        if (has(value, key)) {
            requireValue(typeof value[key] === 'string');
            result[key] = value[key];
        }
    }

    if (has(value, 'options')) {
        requireValue(Array.isArray(value.options) && value.options.length <= 200);

        result.options = value.options.map((option) => {
            requireValue(object(option) && typeof option.value === 'string' && typeof option.label === 'string');

            return { value: option.value, label: option.label };
        });
    }

    if (has(value, 'validation')) {
        requireValue(object(value.validation));
        result.validation = {};

        for (const key of ['min', 'max', 'step', 'min_length', 'max_length']) {
            if (has(value.validation, key)) {
                const rule = value.validation[key];

                requireValue(typeof rule === 'string' || (typeof rule === 'number' && Number.isFinite(rule)));

                result.validation[key] = rule;
            }
        }
    }

    if (has(value, 'default')) {
        requireValue(value.type !== 'password');

        const initial = value.default;

        requireValue(typeof initial === 'string' || (typeof initial === 'number' && Number.isFinite(initial)) || (Array.isArray(initial) && initial.length <= 100 && initial.every((item) => typeof item === 'string')));

        result.default = clone(initial);
    }

    return result;
}

function detail(value, id) {
    const result = summary(value);

    requireValue(result.id === id && Array.isArray(value.fields) && value.fields.length <= 200);

    const fields = value.fields.map(field);

    requireValue(new Set(fields.map((item) => item.key)).size === fields.length);

    return { ...result, fields };
}

function requestError(error) {
    if (error instanceof EditorCatalogueError) {
        return error;
    }

    const status = error?.data?.status ?? error?.status;
    const code = status === 401 || status === 403 ? 'EDITOR_ACCESS_DENIED' : status === 404 ? 'EDITOR_FORM_UNAVAILABLE' : status === 413 ? 'EDITOR_PAGE_TOO_LARGE' : 'EDITOR_LOAD_FAILED';

    return new EditorCatalogueError(code);
}

export function createEditorCatalogueClient(apiFetch, { now = () => Date.now() } = {}) {
    const cache = new Map();
    const scope = (postId) => requireValue(Number.isSafeInteger(postId) && postId > 0, 'EDITOR_CONTEXT_INVALID');
    const identity = (postId, id) => {
        scope(postId);
        requireValue(isCanonicalUuid(id), 'EDITOR_FORM_ID_INVALID');

        return `${postId}:${id}`;
    };
    const fetchData = async (path) => {
        try {
            return await apiFetch({ path, method: 'GET' });
        } catch (error) {
            const safe = requestError(error);

            if (safe.code === 'EDITOR_ACCESS_DENIED') {
                cache.clear();
            }

            throw safe;
        }
    };

    return {
        async page(postId, { after = null, perPage = 20 } = {}) {
            scope(postId);

            requireValue(Number.isInteger(perPage) && perPage >= 1 && perPage <= 20, 'EDITOR_QUERY_INVALID');
            requireValue(after === null || isCanonicalUuid(after), 'EDITOR_QUERY_INVALID');

            const query = new URLSearchParams({ post_id: String(postId), per_page: String(perPage) });

            if (after !== null) {
                query.set('after', after);
            }

            const value = await fetchData(`${ROOT}?${query}`);

            requireValue(object(value) && Array.isArray(value.items) && value.items.length <= perPage);
            requireValue(value.next_after === null || isCanonicalUuid(value.next_after));

            const items = value.items.map(summary);

            requireValue(new Set(items.map((item) => item.id)).size === items.length);

            if (after !== null) {
                requireValue(items.every((item) => item.id > after));
            }

            requireValue(items.every((item, index) => index === 0 || item.id > items[index - 1].id));

            if (value.next_after !== null) {
                requireValue(after === null || value.next_after > after);
                requireValue(items.every((item) => item.id <= value.next_after));
            }

            return { items, next_after: value.next_after };
        },

        async form(postId, id, { refresh = false } = {}) {
            const key = identity(postId, id);
            let entry = cache.get(key);

            if (refresh || (entry && entry.expires <= now())) {
                cache.delete(key);
                entry = undefined;
            }

            if (!entry) {
                entry = { expires: Infinity, promise: null };
                const current = entry;

                entry.promise = fetchData(`${ROOT}/${encodeURIComponent(id)}?post_id=${postId}`).then((value) => {
                    const result = detail(value, id);
                    current.expires = now() + 60000;

                    return result;
                }).catch((error) => {
                    if (cache.get(key) === current) {
                        cache.delete(key);
                    }

                    throw requestError(error);
                });

                cache.set(key, entry);

                while (cache.size > 20) {
                    cache.delete(cache.keys().next().value);
                }
            } else {
                cache.delete(key);
                cache.set(key, entry);
            }

            return clone(await entry.promise);
        },

        clear() {
            cache.clear();
        },
    };
}