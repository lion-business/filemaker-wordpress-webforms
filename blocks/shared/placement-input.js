export const CHOICE_TYPES = ['select', 'radio', 'checkbox'];

export function effectiveInput(source, attributes = {}) {
    if (!source) {
        return { field: null, staleDefault: false };
    }

    const field = { ...source };
    const isChoice = CHOICE_TYPES.includes(source.type);
    const requested = attributes.inputType || source.type;

    if (isChoice && CHOICE_TYPES.includes(requested)) {
        field.type = requested;
    }

    const mode = attributes.defaultMode || 'inherit';
    let staleDefault = false;

    if (mode === 'clear') {
        delete field.default;

    } else if (mode === 'replace') {
        const text = attributes.defaultValue || '';

        field.default = field.type === 'checkbox' ? (text === '' ? [] : text.replace(/\r\n?/g, '\n').split('\n')) : field.type === 'number' ? (text.trim() === '' ? NaN : Number(text)) : text;

    } else if (field.type !== source.type && Object.hasOwn(field, 'default')) {
        if (field.type === 'checkbox') {
            field.default = field.default === '' ? [] : [field.default];

        } else if (Array.isArray(field.default)) {
            if (field.default.length === 1) {
                field.default = field.default[0];

            } else {
                staleDefault = field.default.length > 1;
                delete field.default;

            }
        }
    }

    if (Object.hasOwn(field, 'default')) {
        const values = Array.isArray(field.default) ? field.default : [field.default];
        const choices = new Set((field.options || []).map((option) => option.value));
        const invalidChoice = isChoice && ((field.type === 'checkbox' && (!Array.isArray(field.default) || values.length > 100)) || (field.type !== 'checkbox' && typeof field.default !== 'string')
            || values.some((value) => !choices.has(value)) || new Set(values).size !== values.length);
        const invalidNumber = field.type === 'number' && (!Number.isFinite(field.default) || Math.abs(field.default) > Number.MAX_SAFE_INTEGER || (field.validation?.min !== undefined && field.default < Number(field.validation.min))
            || (field.validation?.max !== undefined && field.default > Number(field.validation.max)));
        const invalidLength = typeof field.default === 'string' && (Array.from(field.default).length > 20000 || (field.validation?.max_length !== undefined && Array.from(field.default).length > Number(field.validation.max_length))
            || (field.validation?.min_length !== undefined && Array.from(field.default).length < Number(field.validation.min_length)));

        if (invalidChoice || invalidNumber || invalidLength || field.type === 'password') {
            staleDefault = true;
            delete field.default;
        }
    }

    return { field, staleDefault };
}