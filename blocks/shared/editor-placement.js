import { isCanonicalUuid } from './editor-catalogue.js';
import staticBlocks from '../../contracts/v1/static-blocks.json';

export function formReference(attributes = {}) {
    const canonical = attributes.canonicalFormId;

    if (canonical !== undefined && canonical !== '') {
        return isCanonicalUuid(canonical) ? { mode: 'canonical', id: canonical } : { mode: 'invalid', id: null };
    }

    if (Number.isSafeInteger(attributes.formId) && attributes.formId > 0) {
        return { mode: 'legacy', id: attributes.formId };
    }

    return { mode: 'none', id: null };
}

export function inspectPlacement(blocks, fields) {
    if (!Array.isArray(blocks) || !Array.isArray(fields)) {
        throw new Error('EDITOR_PLACEMENT_INVALID');
    }

    const visible = fields.filter((item) => item.type !== 'hidden');
    const known = new Set(visible.map((item) => item.key));
    const placed = new Set();
    const unknown = new Set();
    const duplicates = new Set();
    const unsupported = new Set();
    let nestedForms = 0;
    let unassigned = 0;
    let count = 0;

    const walk = (nodes, depth) => {
        if (!Array.isArray(nodes)) {
            throw new Error('EDITOR_PLACEMENT_INVALID');
        }

        if (nodes.length === 0) {
            return;
        }

        if (depth > 32) {
            throw new Error('EDITOR_PLACEMENT_INVALID');
        }

        for (const node of nodes) {
            if (!node || typeof node !== 'object' || ++count > 2000) {
                throw new Error('EDITOR_PLACEMENT_INVALID');
            }

            if (!['filemaker/form', 'filemaker/input', 'filemaker/submit'].includes(node.name) && !staticBlocks.includes(node.name)) {
                unsupported.add(node.name);
                continue;
            }

            if (node.name === 'filemaker/form') {
                nestedForms++;
                continue;
            }

            if (node.name === 'filemaker/input') {
                const key = node.attributes?.inputKey;

                if (typeof key !== 'string' || key === '') {
                    unassigned++;
                } else {
                    if (placed.has(key)) {
                        duplicates.add(key);
                    }

                    placed.add(key);

                    if (!known.has(key)) {
                        unknown.add(key);
                    }
                }
            }

            walk(node.innerBlocks ?? [], depth + 1);
        }
    };

    walk(blocks, 0);

    return {
        placed: [...placed],
        missingRequired: visible.filter((item) => item.required && !placed.has(item.key)).map((item) => item.key),
        unknown: [...unknown],
        duplicates: [...duplicates],
        nestedForms,
        unassigned,
        unsupported: [...unsupported],
    };
}

export function fieldsToInsert(blocks, fields) {
    const existing = new Set(inspectPlacement(blocks, fields).placed);

    return fields.filter((item) => item.type !== 'hidden' && !existing.has(item.key)).map((item) => item.key);
}