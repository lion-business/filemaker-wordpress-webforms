import { __ } from '@wordpress/i18n';
import { PanelBody, SelectControl, TextControl, ToggleControl } from '@wordpress/components';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { formReference } from '../shared/editor-placement.js';

export default function Edit({attributes, setAttributes, context}) {
    const {label, alignment, fullWidth } = attributes;
    const reference = formReference({ formId: context?.['filemaker/formId'], canonicalFormId: context?.['filemaker/canonicalFormId'] });
    const hasForm = reference.mode === 'legacy' || reference.mode === 'canonical';
    const safeLabel = label?.trim() || 'Envoyer';
    const blockProps = useBlockProps({
        className: [
            'filemaker-submit-editor',
            `filemaker-submit-editor--${alignment || 'left'}`,
            fullWidth ? 'filemaker-submit-editor--full' : ''
        ].filter(Boolean).join(' ')
    });

    return (
        <div {...blockProps}>
            <InspectorControls>
                <PanelBody title={__('Submit button settings', 'filemaker-forms')}>
                    <TextControl label={__('Button label', 'filemaker-forms')} value={ label || '' } onChange={(value) => { setAttributes({ label: value }); }}/>
                    <SelectControl label={__('Alignment', 'filemaker-forms')} value={ alignment || 'left' }
                        options={[
                            {
                                label: __('Left', 'filemaker-forms'),
                                value: 'left'
                            },
                            {
                                label: __('Center', 'filemaker-forms'),
                                value: 'center'
                            },
                            {
                                label: __('Right', 'filemaker-forms'),
                                value: 'right'
                            }
                        ]}
                        onChange={(value) => { setAttributes({ alignment: value }); }}
                    />
                    <ToggleControl label={__('Full width', 'filemaker-forms')} checked={Boolean(fullWidth)} onChange={(value) => { setAttributes({ fullWidth: Boolean(value) }); }}/>
                </PanelBody>
            </InspectorControls>
            {!hasForm && (
                <div className="components-notice is-warning">{__('This button must be placed inside a FileMaker Form.', 'filemaker-forms')}</div>
            )}
            <div className="filemaker-submit-editor__preview">
                <button type="button" disabled className="filemaker-submit__button">{safeLabel}</button>
            </div>
        </div>
    );
}