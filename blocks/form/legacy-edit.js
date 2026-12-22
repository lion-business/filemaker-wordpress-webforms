import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { createBlock } from '@wordpress/blocks';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, Notice, PanelBody, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { InnerBlocks, InspectorControls, useBlockProps } from '@wordpress/block-editor';

function collectInputKeys(blocks = []) {
    const keys = [];
    blocks.forEach((block) => {
        if (block?.name === 'filemaker/input') {
            const key = String(block.attributes?.inputKey || '').trim();

            if (key) {
                keys.push(key);
            }
        }

        if (Array.isArray(block?.innerBlocks)) {
            keys.push(...collectInputKeys(block.innerBlocks)
            );
        }
    });

    return keys;
}

export default function Edit({attributes, setAttributes, clientId}) {
    const { formId, resultDisplay = 'inline', successMessage = '', rejectedMessage = '', errorMessage = '' } = attributes;
    const [forms, setForms] = useState([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [insertingInputs, setInsertingInputs] = useState(false);
    const currentFormBlock = useSelect((select) => select('core/block-editor').getBlock(clientId), [clientId]);
    const { insertBlocks } = useDispatch('core/block-editor');
    const loadForms = useCallback(() => {
        setLoading(true);
        setError('');
        
        apiFetch({ path: '/filemaker-forms/v1/forms' })
        .then((data) => {
            if (!Array.isArray(data)) {
                throw new Error(__('Invalid FileMaker forms response.', 'filemaker-forms'));
            }
            
            setForms(data);
        })
        .catch((requestError) => {
            setError(requestError?.message || __('Unable to load FileMaker forms.', 'filemaker-forms'));
        })
        .finally(() => {
            setLoading(false);
        });
    }, []);

    const insertAllInputs = async () => {
        if (!formId || !currentFormBlock) {
            return;
        }

        setInsertingInputs(true);
        setError('');

        try {
            const data = await apiFetch({ path: `/filemaker-forms/v1/forms/${formId}` });

            if (!data || !Array.isArray(data.inputs)) {
                throw new Error(__('Invalid FileMaker form response.', 'filemaker-forms'));
            }

            const existingKeys = new Set(collectInputKeys(currentFormBlock.innerBlocks));
            const blocksToInsert = data.inputs.filter((input) => {
                const key = String(input?.key || '').trim();
                
                return (key !== '' && input?.type !== 'file' && !existingKeys.has(key));
            }).map((input) => {
                return createBlock('filemaker/input', { inputKey: String(input.key) });
            });

            if (blocksToInsert.length === 0) {
                return;
            }

            insertBlocks(blocksToInsert, undefined, clientId);
        } catch (requestError) {
            setError(requestError?.message || __('Unable to insert FileMaker inputs.', 'filemaker-forms'));
        } finally {
            setInsertingInputs(false);
        }
    };

    useEffect(() => { loadForms(); }, [loadForms]);

    const selectedForm = forms.find((form) => Number(form.id) === Number(formId)) || null;
    const formOptions = [{
        label: __('Select a form...', 'filemaker-forms'),
        value: 0
    },
    ...forms.map((form) => ({
        label: form.name || form.form_key || `#${form.id}`,
        value: Number(form.id)
    }))];

    const blockProps = useBlockProps({ className: 'filemaker-form-editor' });

    return (
        <div {...blockProps}>
            <InspectorControls>
                <PanelBody title={__('Form', 'filemaker-forms')}>
                    <SelectControl label={__('FileMaker form', 'filemaker-forms')} value={Number(formId) || 0} options={formOptions} onChange={(value) => {setAttributes({ formId: Number(value) });}}/>
                    <Button variant="secondary" onClick={loadForms} disabled={loading}>{__('Refresh forms', 'filemaker-forms')}</Button>
                    {' '}
                    <Button variant="secondary" onClick={insertAllInputs} disabled={!selectedForm || insertingInputs}>{insertingInputs ? __('Adding inputs...', 'filemaker-forms') : __('Insert all inputs', 'filemaker-forms')}</Button>
                    {selectedForm && (
                        <div>
                            <p><strong>{__('Form key:', 'filemaker-forms')}</strong>{' '}{selectedForm.form_key}</p>
                            <p><strong>{__('FileMaker ID:', 'filemaker-forms')}</strong>{' '}{selectedForm.filemaker_id}</p>
                            <p><strong>{__('Version:', 'filemaker-forms')}</strong>{' '}{selectedForm.version}</p>
                        </div>
                    )}
                </PanelBody>
                <PanelBody title={__('Submission result', 'filemaker-forms')} initialOpen={true}>
                    <SelectControl label={__('Display result', 'filemaker-forms')} value={resultDisplay} options={[{
                        label: __('Inline', 'filemaker-forms'),
                        value: 'inline'
                    }, {
                        label: __('Overlay', 'filemaker-forms'),
                        value: 'overlay'
                    }, {
                        label: __('None', 'filemaker-forms'),
                        value: 'none'
                    }]}
                    onChange={(value) => {setAttributes({ resultDisplay: value });}}
                    />
                    {resultDisplay !== 'none' && (
                        <>
                            <TextControl label={__('Success message', 'filemaker-forms')} value={successMessage} placeholder="Merci. Votre demande a bien été envoyée." onChange={(value) => {setAttributes({ successMessage: value });}} help={__('Leave empty to use the default French message.', 'filemaker-forms')}/>
                            <TextControl label={__('Rejected message', 'filemaker-forms')} value={rejectedMessage} placeholder="Votre demande n’a pas pu être acceptée. Veuillez vérifier les informations saisies." onChange={(value) => {setAttributes({ rejectedMessage: value });}} help={__('Shown when FileMaker validates the submission but rejects it.', 'filemaker-forms')}/>
                            <TextControl label={__('Technical error message', 'filemaker-forms')} value={errorMessage} placeholder="Une erreur technique est survenue. Veuillez réessayer plus tard." onChange={(value) => {setAttributes({ errorMessage: value });}} help={__('Shown when the submission cannot be processed because of a technical error.', 'filemaker-forms')}/>
                        </>
                    )}
                </PanelBody>
            </InspectorControls>
            {loading && (
                <Spinner />
            )}
            {error && (
                <Notice status="error" isDismissible={false}>{error}</Notice>
            )}
            {!loading && !error && forms.length === 0 && (
                <Notice status="warning" isDismissible={false}>{__('No synchronized FileMaker forms are available. Synchronize the forms from Settings → FileMaker Forms.', 'filemaker-forms')}</Notice>
            )}
            {formId > 0 && !loading && forms.length > 0 && !selectedForm && (
                <Notice status="warning" isDismissible={false}>{__('The previously selected FileMaker form is no longer available. Select another synchronized form.', 'filemaker-forms')}</Notice>
            )}
            {!formId && (
                <Notice status="info" isDismissible={false}>{__('Select a FileMaker form, then add FileMaker Input blocks inside this form.', 'filemaker-forms')}</Notice>
            )}
            <InnerBlocks renderAppender={formId ? InnerBlocks.ButtonBlockAppender : false}/>
        </div>
    );
}