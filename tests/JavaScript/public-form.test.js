import { it } from 'vitest';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../blocks/form/view.js', import.meta.url), 'utf8');
const origin = 'https://example.test';
const endpoint = (id) => `${origin}/wp-admin/admin-post.php?action=filemaker_form_prepare_v2&fm_page=12&fm_placement=${id}`;
const flush = () => new Promise((resolve) => setImmediate(resolve));

function host(id = 'one') {
    const content = {
        value: 'disabled-preview',
        replaceChildren(fragment) {
            this.value = fragment;
        }
    };
    const error = { hidden: true };
    const retry = {
        hidden: true,
        events: {},
        addEventListener(name, callback) {
            this.events[name] = callback;
        }
    };
    const controls = {
        '[data-fm-form-content]': content,
        '[data-fm-form-error]': error,
        '[data-fm-form-retry]': retry
    };

    return {
        dataset: { fmPrepareUrl: endpoint(id) },
        attributes: {},
        content,
        error,
        retry,
        querySelector: (selector) => controls[selector],
        setAttribute(name, value) {
            this.attributes[name] = value;
        }
    };
}

function liveForm(url, credentials = true) {
    const action = new URL(url);
    action.searchParams.set('action', 'filemaker_form_submit_v2');

    return {
        tagName: 'FORM',
        getAttribute: (name) => name === 'method' ? 'post' : action.href,
        querySelector: () => credentials ? { value: 'server-issued-value' } : null
    };
}

function response(html = 'valid') {
    return {
        ok: true,
        headers: { get: () => 'application/json; charset=UTF-8' },
        json: async () => ({ html })
    };
}

function run(hosts, fetcher, { invalidCredentials = false, result = false } = {}) {
    const calls = [];
    const timers = [];
    const message = {
        textContent: 'Answers received.',
        focused: false,
        querySelector: () => null,
        setAttribute() {},
        focus() {
            this.focused = true;
        },
        scrollIntoView() {}
    };

    const location = {
        origin,
        href: `${origin}/contact/?fm_result=accepted&fm_placement=one&fm_result_nonce=token`
    };

    const history = {
        replaceState(state, title, url) {
            this.url = url;
        }
    };

    const document = {
        readyState: 'complete',
        querySelectorAll: (selector) => selector === '[data-fm-auto-form]' ? hosts : (result ? [message] : []),
        createElement() {
            return {
                set innerHTML(value) {
                    const form = value === 'valid' ? liveForm(calls.at(-1).url, !invalidCredentials) : null;

                    this.content = {
                        firstElementChild: form,
                        children: form ? [form] : []
                    };
                }
            };
        }
    };

    runInNewContext(source, {
        window: { location, history },
        document,
        URL,
        AbortController,
        setTimeout(callback) {
            timers.push(callback);
            
            return timers.length;
        },
        clearTimeout() {},
        fetch(url, options) {
            calls.push({ url, options });
            
            return fetcher(url, options, calls.length);
        }
    });

    return { calls, timers, message, location, history };
}

it('automatically prepares the form in place using a private empty POST', async () => {
    const item = host();
    const env = run([item], async () => response());

    await flush();

    assert.equal(item.dataset.fmState, 'ready');
    assert.notEqual(item.content.value, 'disabled-preview');
    assert.equal(item.attributes['aria-busy'], 'false');
    assert.equal(env.calls.length, 1);

    const request = env.calls[0];

    assert.equal(request.url, endpoint('one'));
    assert.equal(request.options.method, 'POST');
    assert.equal(request.options.body, '');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.cache, 'no-store');
    assert.equal(request.options.redirect, 'error');
    assert.equal(request.options.headers.Accept, 'application/json');

    assert.equal(env.location.href, `${origin}/contact/?fm_result=accepted&fm_placement=one&fm_result_nonce=token`);
});

it('keeps the preview on failure and retries only after the visitor asks', async () => {
    const item = host();
    const env = run([item], async (url, options, count) => count === 1 ? { ok: false } : response());

    await flush();

    assert.equal(item.dataset.fmState, 'error');
    assert.equal(item.content.value, 'disabled-preview');
    assert.equal(item.content.hidden, true);
    assert.equal(item.error.hidden, false);
    assert.equal(item.retry.hidden, false);

    await flush();
    assert.equal(env.calls.length, 1);

    item.retry.events.click();
    await flush();

    assert.equal(env.calls.length, 2);
    assert.equal(item.dataset.fmState, 'ready');
    assert.equal(item.content.hidden, false);
    assert.equal(item.error.hidden, true);
});

it('serializes forms so the first browser cookie is established before preparing another', async () => {
    let release;
    const first = new Promise((resolve) => {
        release = resolve;
    });

    const items = [host('one'), host('two')];
    const env = run(items, (url, options, count) => count === 1 ? first : Promise.resolve(response()));

    await flush();
    assert.equal(env.calls.length, 1);

    release(response());
    await flush();

    assert.equal(env.calls.length, 2);
    assert.equal(items[0].dataset.fmState, 'ready');
    assert.equal(items[1].dataset.fmState, 'ready');
});

it('rejects malformed HTML and forms without submission credentials', async () => {
    for (const invalidCredentials of [false, true]) {
        const item = host();

        run([item], async () => response(invalidCredentials ? 'valid' : 'invalid'), { invalidCredentials });

        await flush();

        assert.equal(item.dataset.fmState, 'error');
        assert.equal(item.content.value, 'disabled-preview');
    }
});

it('rejects a cross-origin initialization URL before sending a request', async () => {
    const item = host();
    item.dataset.fmPrepareUrl = 'https://another.example/prepare';

    const env = run([item], async () => response());
    await flush();

    assert.equal(env.calls.length, 0);
    assert.equal(item.dataset.fmState, 'error');
});

it('preserves the existing submission result while preparing the next form', async () => {
    const item = host();
    const env = run([item], async () => response(), { result: true });

    await flush();

    assert.equal(item.dataset.fmState, 'ready');
    assert.equal(env.message.textContent, 'Answers received.');
    assert.equal(env.message.focused, true);
    assert.equal(new URL(env.history.url).search, '');
});

it('shows an inline error on timeout without navigating or retrying automatically', async () => {
    const item = host();
    const env = run([item], (url, options) => new Promise((resolve, reject) => {
        options.signal.addEventListener('abort', () => reject(new Error('aborted')));
    }));

    await flush();
    env.timers[0]();
    await flush();

    assert.equal(item.dataset.fmState, 'error');
    assert.equal(item.attributes['aria-busy'], 'false');
    assert.equal(item.retry.hidden, false);
    assert.equal(item.content.value, 'disabled-preview');
    assert.equal(env.calls.length, 1);
});