import { it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../assets/admin.js', import.meta.url), 'utf8');

function editor(connectorValue) {
    const listeners = {};
    const connector = {
        value: connectorValue,
        addEventListener(name, callback) {
            listeners[name] = callback;
        },
    };

    const inputs = Object.fromEntries(['base_url', 'dsn', 'database', 'network_addresses'].map((name) => {
        const row = { hidden: false };
        const input = { value: `retained-${name}`, closest: () => row };

        return [name, { input, row }];
    }));

    const form = {
        querySelector(selector) {
            const name = selector.match(/name="([^"]+)"/)?.[1];

            return name === 'connector' ? connector : inputs[name]?.input;
        }
    };

    return { form, connector, inputs, listeners };
}

function initialize(editors) {
    runInNewContext(source, {
        document: {
            readyState: 'complete',
            addEventListener() {},
            querySelectorAll: () => editors.map((item) => item.form)
        }
    });
}

it('shows the fields appropriate to the saved connector', () => {
    const api = editor('data_api');
    const odata = editor('odata');
    const odbc = editor('odbc');

    initialize([api, odata, odbc]);

    for (const item of [api, odata]) {
        expect(item.inputs.base_url.row.hidden).toBe(false);
        expect(item.inputs.dsn.row.hidden).toBe(true);
        expect(item.inputs.database.row.hidden).toBe(true);
        expect(item.inputs.network_addresses.row.hidden).toBe(false);
    }

    expect(odbc.inputs.base_url.row.hidden).toBe(true);
    expect(odbc.inputs.dsn.row.hidden).toBe(false);
    expect(odbc.inputs.database.row.hidden).toBe(false);
    expect(odbc.inputs.network_addresses.row.hidden).toBe(true);
});

it('switches connector fields without losing entered values', () => {
    const item = editor('data_api');

    initialize([item]);

    item.connector.value = 'odbc';
    item.listeners.change();

    expect(item.inputs.network_addresses.row.hidden).toBe(true);
    expect(item.inputs.base_url.row.hidden).toBe(true);
    expect(item.inputs.dsn.row.hidden).toBe(false);

    item.connector.value = 'odata';
    item.listeners.change();

    expect(item.inputs.base_url.row.hidden).toBe(false);
    expect(item.inputs.dsn.row.hidden).toBe(true);

    for (const [name, field] of Object.entries(item.inputs)) {
        expect(field.input.value).toBe(`retained-${name}`);
    }
});