document.addEventListener('click', (event) => {
    const button = event.target.closest('.fmff-password-toggle');
    if (!button) {
        return;
    }

    const inputId = button.getAttribute('aria-controls');
    if (!inputId) {
        return;
    }

    const input = document.getElementById(inputId);
    if (!input) {
        return;
    }

    const isVisible = input.type === 'text';
    input.type = isVisible ? 'password' : 'text';

    button.setAttribute('aria-pressed', isVisible ? 'false' : 'true');

    button.textContent = isVisible ? button.dataset.showLabel : button.dataset.hideLabel;
});

(() => {
    const initializeConnectionEditors = () => {
        document.querySelectorAll('[data-fmforms-connection-editor]').forEach((form) => {
            const connector = form.querySelector('[name="connector"]');

            if (!connector) {
                return;
            }

            const synchronize = () => {
                const isOdbc = connector.value === 'odbc';

                for (const name of ['base_url', 'dsn', 'database', 'network_addresses']) {
                    const input = form.querySelector(`[name="${name}"]`);
                    const row = input?.closest('tr');

                    if (!input || !row) {
                        continue;
                    }

                    row.hidden = ['base_url', 'network_addresses'].includes(name) ? isOdbc : !isOdbc;
                }
            };

            connector.addEventListener('change', synchronize);
            synchronize();
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeConnectionEditors, { once: true });
    } else {
        initializeConnectionEditors();
    }
})();

(() => {
    const initializeAssistantReview = () => {
        document.querySelectorAll('[data-fmforms-assistant-wizard]').forEach((form) => {
            const fields = form.querySelector('[data-fmforms-assistant-fields]');
            const review = form.querySelector('[data-fmforms-assistant-review]');
            const title = form.querySelector('[data-fmforms-review-title]');
            const rows = form.querySelector('[data-fmforms-review-rows]');
            const error = form.querySelector('[data-fmforms-selection-error]');
            const next = form.querySelector('[data-fmforms-review-next]');
            const back = form.querySelector('[data-fmforms-review-back]');
            const save = form.querySelector('[data-fmforms-review-save]');
            const name = form.querySelector('[name="assistant_name"]');

            if (![fields, review, title, rows, error, next, back, save, name].every(Boolean)) {
                return;
            }

            let reviewing = false;

            const setStep = (step) => {
                document.querySelectorAll('[data-fmforms-progress]').forEach((item) => {
                    if (Number(item.dataset.fmformsProgress) === step) {
                        item.setAttribute('aria-current', 'step');
                    } else {
                        item.removeAttribute('aria-current');
                    }
                });
            };

            const showFields = () => {
                reviewing = false;
                fields.hidden = false;
                review.hidden = true;
                next.hidden = false;
                back.hidden = true;
                save.hidden = true;
                setStep(3);
            };

            const showReview = () => {
                if (!form.reportValidity()) {
                    return;
                }

                const selected = Array.from(form.querySelectorAll('[data-fmforms-field-row]')).filter((row) => row.querySelector('[data-review-value="include"]').checked);

                error.hidden = selected.length !== 0;

                if (selected.length === 0) {
                    error.focus();
                    
                    return;
                }

                rows.replaceChildren();

                for (const field of selected) {
                    const input = (key) => field.querySelector(`[data-review-value="${key}"]`);
                    const values = [
                        input('field').value,
                        input('label').value,
                        input('type').value,
                        input('required').checked ? form.dataset.yes : form.dataset.no,
                        input('default_enabled').checked ? input('default_value').value : form.dataset.noDefault,
                        input('max_length').value,
                        input('choices').value
                    ];

                    const row = document.createElement('tr');

                    for (const value of values) {
                        const cell = document.createElement('td');
                        cell.textContent = value;
                        row.append(cell);
                    }

                    rows.append(row);
                }

                title.textContent = name.value;
                fields.hidden = true;
                review.hidden = false;
                next.hidden = true;
                back.hidden = false;
                save.hidden = false;
                reviewing = true;
                setStep(4);
                title.focus();
            };

            next.addEventListener('click', showReview);

            back.addEventListener('click', () => {
                showFields();
                name.focus();
            });

            form.addEventListener('submit', (event) => {
                if (!reviewing) {
                    event.preventDefault();
                    showReview();
                }
            });

            showFields();
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeAssistantReview, { once: true });
    } else {
        initializeAssistantReview();
    }
})();