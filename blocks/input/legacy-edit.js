import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Notice, PanelBody, SelectControl, Spinner, ToggleControl } from '@wordpress/components';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';

function InputPreview({input, showLabel}) {
    if (!input) {
        return null;
    }

    const label = input.label || input.key || '';
    const type = input.type || 'text';
    const placeholder = input.placeholder || '';
    const options = Array.isArray(input.options) ? input.options : [];

    return (
        <div className={`filemaker-field filemaker-field--${type}`}>
            {showLabel && type !== 'hidden' && (
                <div className="filemaker-field__label">{label}
                    {input.required && (
                        <>{' '}<span aria-hidden="true">*</span></>
                    )}
                </div>
            )}
            {type === 'textarea' && (
                <textarea disabled className="filemaker-field__control" placeholder={placeholder}/>
            )}
            {type === 'select' && (
                <select disabled className="filemaker-field__control" defaultValue="">
                    <option value="">{__('Select...', 'filemaker-forms')}</option>
                    {options.map((option, index) => (
                        <option key={`${option.value}-${index}`} value={option.value}>{option.label}</option>
                    ))}
                </select>
            )}
            {type === 'radio' && (
                <div className="filemaker-field__choices">
                    {options.map((option, index) => (
                        <label key={`${option.value}-${index}`} className="filemaker-field__choice"><input type="radio" disabled/><span>{option.label}</span></label>
                    ))}
                </div>
            )}
            {type === 'checkbox' && (
                <div className="filemaker-field__choices">
                    {options.map((option, index) => (
                        <label key={`${option.value}-${index}`} className="filemaker-field__choice"><input type="checkbox" disabled/><span>{option.label}</span></label>
                    ))}
                </div>
            )}
            {['textarea', 'select', 'radio', 'checkbox', 'hidden'].includes(type) === false && (
                <input disabled type={type === 'currency' ? 'number' : type === 'phone' ? 'tel' : type === 'datetime' ? 'datetime-local' : type} className="filemaker-field__control" placeholder={placeholder}/>
            )}
        </div>
    );
}

export default function Edit({attributes, setAttributes, context}) {
    const { inputKey, showLabel = true } = attributes;
    const formId = Number(context?.['filemaker/formId'] || 0);
    const [form, setForm] = useState(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        let cancelled = false;
        setForm(null);
        setError('');

        if (!formId) {
            return () => { cancelled = true; };
        }

        setLoading(true);

        apiFetch({path: `/filemaker-forms/v1/forms/${formId}`})
            .then((data) => {
                if (cancelled) {
                    return;
                }

                if (!data || !Array.isArray(data.inputs)) {
                    throw new Error(__('Invalid FileMaker form response.', 'filemaker-forms'));
                }

                setForm(data);

                if (inputKey) {
                    const stillExists = data.inputs.some((input) => String(input.key) === String(inputKey) && input.type !== 'file');

                    if (!stillExists) {
                        setAttributes({inputKey: ''});
                    }
                }
            })
            .catch((requestError) => {
                if (cancelled) {
                    return;
                }

                setError(requestError?.message || __('Unable to load FileMaker inputs.', 'filemaker-forms'));
            })
            .finally(() => {
                if (!cancelled) {
                    setLoading(false);
                }
            });

        return () => { cancelled = true; };
    }, [formId, inputKey, setAttributes]);

    const inputs = Array.isArray(form?.inputs) ? form.inputs : [];
    const supportedInputs = inputs.filter((input) => input.type !== 'file');
    const selectedInput = supportedInputs.find((input) => String(input.key) === String(inputKey)) || null;
    const inputOptions = [{
        label: __('Select an input...', 'filemaker-forms'),
        value: ''
    },
    ...supportedInputs.map((input) => ({
        label: input.label || String(input.key),
        value: String(input.key)
    }))];

    const blockProps = useBlockProps({className: 'filemaker-input-editor'});

    return (
        <div {...blockProps}>
            <InspectorControls>
                <PanelBody title={__('Input', 'filemaker-forms')}>
                    {formId > 0 && (
                        <SelectControl label={__('FileMaker input', 'filemaker-forms')} value={inputKey || ''} options={inputOptions} onChange={(value) => {setAttributes({inputKey: value});}}/>
                    )}
                    <ToggleControl label={__('Show label', 'filemaker-forms')} checked={Boolean(showLabel)} onChange={(value) => {setAttributes({showLabel: Boolean(value)});}} help={__('When disabled, the label remains available to screen readers.', 'filemaker-forms')}/>

                    {selectedInput && (
                        <div>
                            <p><strong>{__('Type:', 'filemaker-forms')}</strong>{' '}{selectedInput.type}</p>
                            <p><strong>{__('Required:', 'filemaker-forms')}</strong>{' '}{selectedInput.required ? __('Yes', 'filemaker-forms') : __('No', 'filemaker-forms')}</p>
                            <p><strong>{__('FileMaker key:', 'filemaker-forms')}</strong>{' '}{selectedInput.key}</p>
                        </div>
                    )}
                </PanelBody>
            </InspectorControls>
            {!formId && (
                <Notice status="warning" isDismissible={false}>{__('This input must be placed inside a FileMaker Form with a selected form.', 'filemaker-forms')}</Notice>
            )}
            {formId > 0 && loading && (
                <Spinner />
            )}
            {formId > 0 && error && (
                <Notice status="error" isDismissible={false}>{error}</Notice>
            )}
            {formId > 0 && !loading && !error && !inputKey && (
                <SelectControl label={__('FileMaker input', 'filemaker-forms')} value="" options={inputOptions} onChange={(value) => {setAttributes({inputKey: value});}}/>
            )}
            {selectedInput && (
                <InputPreview input={selectedInput} showLabel={Boolean(showLabel)}/>
            )}
        </div>
    );
}