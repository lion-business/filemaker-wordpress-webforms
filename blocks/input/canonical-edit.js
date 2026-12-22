import { __ } from '@wordpress/i18n';
import { Button, Notice, PanelBody, SelectControl, Spinner, ToggleControl, TextareaControl } from '@wordpress/components';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { isCanonicalUuid } from '../shared/editor-catalogue.js';
import { editorError, forms, useCanonicalForm, useEditorPostId } from '../shared/editor-session.js';
import { CHOICE_TYPES, effectiveInput } from '../shared/placement-input.js';

function Preview({ field, showLabel, id }) {
    const labelClass = showLabel ? 'filemaker-field__label' : 'screen-reader-text';
    const helpId = field.help ? `${id}-help` : undefined;
    const label = (<>{field.label} {field.required && <span aria-hidden="true"> *</span>}</>);
    const common = { id, disabled: true, className: 'filemaker-field__control', 'aria-describedby': helpId, placeholder: field.placeholder || '' };
    let control;

    if (field.type === 'radio' || field.type === 'checkbox') {
        const selected = Array.isArray(field.default) ? field.default : [field.default];

        control = (
            <fieldset disabled aria-describedby={helpId}>
                <legend className={labelClass}>{label}</legend>
                {(field.options || []).map((option) => (
                    <label key={option.value} className="filemaker-field__choice">
                        <input type={field.type} name={id} value={option.value} defaultChecked={selected.includes(option.value)} />
                        {option.label}
                    </label>
                ))}
            </fieldset>
        );
    } else {
        control = (
            <>
                <label htmlFor={id} className={labelClass}>{label}</label>
                {field.type === 'textarea' ? (
                    <textarea {...common} defaultValue={field.default ?? ''} />
                ) : field.type === 'select' ? (
                    <select {...common} defaultValue={field.default ?? ''}>
                        <option value="">{__('Select...', 'filemaker-forms')}</option>
                        {(field.options || []).map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                ) : (
                    <input {...common} type={{ phone: 'tel', currency: 'text', datetime: 'text' }[field.type] || field.type} defaultValue={ field.type === 'password' ? '' : field.default ?? '' } />
                )}
            </>
        );
    }

    return (<div className={`filemaker-field filemaker-field--${field.type}`}>{control} {field.help && <p id={helpId}>{field.help}</p>}</div>);
}

export default function CanonicalInputEdit({ attributes, setAttributes, context, clientId }) {
    const id = context?.['filemaker/canonicalFormId'] || '';
    const postId = useEditorPostId();
    const current = useCanonicalForm(postId, id);
    const key = attributes.inputKey || '';
    const sourceField = current.data?.fields.find((item) => item.key === key);
    const { field, staleDefault } = effectiveInput(sourceField, attributes);
    const options = [{ value: '', label: __('Select a field...', 'filemaker-forms') }, ...(current.data?.fields || []).map((item) => ({ value: item.key, label: item.label}))];

    if (key && !field) {
        options.push({ value: key, label: `${__('Saved mapping:', 'filemaker-forms')} ${key}` });
    }

    const props = useBlockProps({ className: 'filemaker-input-editor' });

    return (
        <div {...props}>
            <InspectorControls>
                <PanelBody title={__('Input', 'filemaker-forms')}>
                    <SelectControl label={__('Field', 'filemaker-forms')} value={key} options={options} disabled={current.status !== 'ready'} 
                        onChange={(inputKey) => setAttributes({inputKey, inputType: '', defaultMode: 'inherit', defaultValue: ''})} />
                    <ToggleControl label={__('Show label', 'filemaker-forms')} checked={attributes.showLabel !== false} onChange={(showLabel) => setAttributes({ showLabel })} help={__('Hidden labels remain available to screen readers.', 'filemaker-forms')} />
                    {sourceField && CHOICE_TYPES.includes(sourceField.type) && (<SelectControl label={__('List control', 'filemaker-forms')} value={attributes.inputType || ''}
                        options={[
                            { value: '', label: __('Use form definition', 'filemaker-forms') },
                            { value: 'select', label: __('Select', 'filemaker-forms') },
                            { value: 'radio', label: __('Radio buttons', 'filemaker-forms') },
                            { value: 'checkbox', label: __('Checkboxes', 'filemaker-forms') }
                        ]} onChange={(inputType) => setAttributes({ inputType })}/>
                    )}
                    {sourceField && sourceField.type !== 'password' && (<><SelectControl label={__('Default value for this placement', 'filemaker-forms')} value={attributes.defaultMode || 'inherit'}
                        options={[
                            { value: 'inherit', label: __('Use form definition', 'filemaker-forms') },
                            { value: 'replace', label: __('Replace default', 'filemaker-forms') },
                            { value: 'clear', label: __('Clear default', 'filemaker-forms') }
                        ]} onChange={(defaultMode) => setAttributes({ defaultMode })} />
                            {attributes.defaultMode === 'replace' && (<TextareaControl label={__('Replacement default', 'filemaker-forms')} value={attributes.defaultValue || ''} help={__('For choices, use their values rather than labels. For checkboxes, enter one value per line.', 'filemaker-forms')}
                                onChange={(defaultValue) => setAttributes({ defaultValue })} />
                            )}
                        </>
                    )}
                    <Button variant="secondary" disabled={ !postId || !isCanonicalUuid(id) || current.status === 'loading' } onClick={() => { void forms.refresh(postId, id); }}>{__('Refresh definition', 'filemaker-forms')}</Button>
                </PanelBody>
            </InspectorControls>
            {(!postId || !isCanonicalUuid(id)) && (
                <Notice status="warning" isDismissible={false}>{__('Place this input inside a form with a selected canonical definition in the post editor.', 'filemaker-forms')}</Notice>
            )}
            {current.status === 'loading' && <Spinner/>}
            {current.error && (<Notice status="error" isDismissible={false}>{editorError(current.error)}</Notice>)}
            {current.status === 'ready' && key && !field && (
                <Notice status="warning" isDismissible={false}>{__('The mapped field is no longer in this definition. Its saved key has been preserved; select a replacement explicitly.', 'filemaker-forms')}</Notice>
            )}
            {current.status === 'ready' && !key && (<SelectControl label={__('Field', 'filemaker-forms')} value="" options={options} 
                onChange={(inputKey) => setAttributes({inputKey, inputType: '', defaultMode: 'inherit', defaultValue: ''})} />
            )}
            {staleDefault && (<Notice status="warning" isDismissible={false}>{__('This default is no longer valid for the selected control or choices. It will be ignored. Replace or clear it.', 'filemaker-forms')}</Notice>)}
            {field && (
                <Preview key={`${id}:${current.data.revision}:${key}:${JSON.stringify(attributes)}`} field={field} showLabel={attributes.showLabel !== false} id={`fm-preview-${clientId}`} />
            )}
        </div>
    );
}