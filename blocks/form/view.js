(() => {
    let queue = Promise.resolve();

    function prepare(host) {
        if (host.dataset.fmState === 'ready' || host.dataset.fmState === 'loading') {
            return Promise.resolve();
        }

        const content = host.querySelector('[data-fm-form-content]');
        const error = host.querySelector('[data-fm-form-error]');
        const retry = host.querySelector('[data-fm-form-retry]');

        if (!content || !error || !retry) {
            return Promise.resolve();
        }

        host.dataset.fmState = 'loading';
        host.setAttribute('aria-busy', 'true');
        error.hidden = true;
        retry.hidden = true;
        content.hidden = false;

        return (async () => {
            let timeout;

            try {
                const endpoint = new URL(host.dataset.fmPrepareUrl, window.location.href);

                if (endpoint.origin !== window.location.origin) {
                    throw new Error('FORM_ORIGIN_INVALID');
                }

                const controller = new AbortController();
                timeout = setTimeout(() => controller.abort(), 20000);

                const response = await fetch(endpoint.href, {
                    method: 'POST',
                    mode: 'same-origin',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'error',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                    },
                    body: '',
                    signal: controller.signal
                });

                if (!response.ok || !response.headers.get('Content-Type')?.toLowerCase().includes('application/json')) {
                    throw new Error('FORM_PREPARE_FAILED');
                }

                const body = await response.json();

                if (typeof body?.html !== 'string' || body.html === '') {
                    throw new Error('FORM_RESPONSE_INVALID');
                }

                const template = document.createElement('template');
                template.innerHTML = body.html;

                const form = template.content.firstElementChild;

                if (template.content.children.length !== 1 || form?.tagName !== 'FORM' || form.getAttribute('method')?.toLowerCase() !== 'post') {
                    throw new Error('FORM_RESPONSE_INVALID');
                }

                const action = new URL(form.getAttribute('action'), window.location.href);

                if (action.origin !== endpoint.origin || action.pathname !== endpoint.pathname || action.searchParams.get('action') !== 'filemaker_form_submit_v2'
                    || action.searchParams.get('fm_page') !== endpoint.searchParams.get('fm_page') || action.searchParams.get('fm_placement') !== endpoint.searchParams.get('fm_placement')) {
                    throw new Error('FORM_ACTION_INVALID');
                }

                for (const name of ['fm_context', '_wpnonce', 'fm_request_id']) {
                    if (!form.querySelector(`input[name="${name}"]`)?.value) {
                        throw new Error('FORM_CREDENTIALS_MISSING');
                    }
                }

                content.replaceChildren(template.content);
                host.dataset.fmState = 'ready';

            } catch {
                host.dataset.fmState = 'error';
                content.hidden = true;
                error.hidden = false;
                retry.hidden = false;

            } finally {
                clearTimeout(timeout);
                host.setAttribute('aria-busy', 'false');

            }
        })();
    }

    function schedule(host) {
        queue = queue.then(() => prepare(host));
    }

    function init() {
        const results = document.querySelectorAll('[data-fm-result="1"]');

        if (results.length > 0) {
            const message = results[0].querySelector('[role="status"]') || results[0];
            message.setAttribute('tabindex', '-1');
            message.focus({ preventScroll: true });
            message.scrollIntoView({ block: 'center', behavior: 'auto' });

            if (typeof window.history?.replaceState === 'function') {
                const url = new URL(window.location.href);

                for (const key of ['fm_result', 'fm_placement', 'fm_result_nonce']) {
                    url.searchParams.delete(key);
                }

                window.history.replaceState(window.history.state, '', url.toString());
            }
        }

        document.querySelectorAll('[data-fm-auto-form]').forEach((host) => {
            host.querySelector('[data-fm-form-retry]')?.addEventListener('click', () => schedule(host));

            schedule(host);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });

    } else {
        init();
        
    }
})();