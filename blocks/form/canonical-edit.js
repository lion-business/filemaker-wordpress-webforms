import { __ } from '@wordpress/i18n';
import { createBlock } from '@wordpress/blocks';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { Button, Notice, PanelBody, SelectControl, Spinner, TextareaControl, ToggleControl } from '@wordpress/components';
import { InnerBlocks, InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { isCanonicalUuid } from '../shared/editor-catalogue.js';
import { fieldsToInsert, inspectPlacement } from '../shared/editor-placement.js';
import { editorError, forms, useCanonicalForm, useCataloguePage, useEditorPostId } from '../shared/editor-session.js';

export default function CanonicalEdit({ attributes, setAttributes, clientId }) {
    const id = attributes.canonicalFormId || '';
    const postId = useEditorPostId();
    const page = useCataloguePage(postId);
    const current = useCanonicalForm(postId, id);
    const form = current.data;
    const { insertBlocks } = useDispatch('core/block-editor');
    const tree = useSelect((registry) => {
        const editor = registry('core/block-editor');

        return { children: editor.getBlock(clientId)?.innerBlocks ?? [], nested: editor.getBlockParents(clientId).some((parent) => editor.getBlockName(parent) === 'filemaker/form') };
    }, [clientId]);
    let placement = null;
    let placementError = false;

    try {
        if (form) {
            placement = inspectPlacement(tree.children, form.fields);
        }
    } catch {
        placementError = true;
    }

    const options = [{ value: '', label: __('Select a form...', 'filemaker-forms') }, ...page.items.map((item) => ({ value: item.id, label: `${item.name} (${item.key})` }))];

    if (id && !page.items.some((item) => item.id === id)) {
        options.push({ value: id, label: form?.name || __('Previously selected form', 'filemaker-forms') });
    }

    const refresh = () => {
        if (!postId) {
            return;
        }

        void page.refresh();

        if (isCanonicalUuid(id)) {
            void forms.refresh(postId, id);
        }
    };

    const insert = () => {
        const actual = select('core/block-editor').getBlock(clientId);

        if (!form || current.status !== 'ready' || actual?.attributes?.canonicalFormId !== id || select('core/editor').getCurrentPostId() !== postId) {
            return;
        }

        const missing = fieldsToInsert(actual.innerBlocks ?? [], form.fields);

        if (missing.length) {
            insertBlocks(missing.map((inputKey) => createBlock('filemaker/input', { inputKey })), undefined, clientId);
        }
    };

    const blockProps = useBlockProps({ className: 'filemaker-form-editor' });
    const stateLabels = { draft: __('Draft', 'filemaker-forms'), active: __('Active', 'filemaker-forms'), disabled: __('Disabled', 'filemaker-forms') };
    const placementLabels = {
        missingRequired: __('Required fields not placed:', 'filemaker-forms'),
        unknown: __('Unknown field mappings:', 'filemaker-forms'),
        duplicates: __('Repeated field mappings:', 'filemaker-forms'),
        unsupported: __('Reusable blocks, template parts and query-based content are not supported inside this form yet:', 'filemaker-forms'),
    };

    return (
        <div {...blockProps}>
            <InspectorControls>
                <PanelBody title={__('Submission settings', 'filemaker-forms')} initialOpen={false}>
                    <ToggleControl label={__('Enable honeypot', 'filemaker-forms')} checked={attributes.honeypotEnabled !== false} help={__('Adds an empty trap field to this form placement.', 'filemaker-forms')}
                        onChange={(honeypotEnabled) => setAttributes({ honeypotEnabled })} />
                    <TextareaControl label={__('Honeypot label', 'filemaker-forms')} value={attributes.honeypotLabel || ''} help={__('Leave empty to use the default label.', 'filemaker-forms')}
                        onChange={(honeypotLabel) => setAttributes({ honeypotLabel })} />
                    <TextareaControl label={__('Success message', 'filemaker-forms')} value={attributes.successMessage || ''} help={__('Shown once WordPress has saved the answers, independently of FileMaker delivery.', 'filemaker-forms')}
                        onChange={(successMessage) => setAttributes({ successMessage })} />
                    <TextareaControl label={__('Rejected message', 'filemaker-forms')} value={attributes.rejectedMessage || ''} onChange={(rejectedMessage) => setAttributes({ rejectedMessage })} />
                    <TextareaControl label={__('Error message', 'filemaker-forms')} value={attributes.errorMessage || ''} onChange={(errorMessage) => setAttributes({ errorMessage })} />
                </PanelBody>
                <PanelBody title={__('Form', 'filemaker-forms')}>
                    <SelectControl label={__('Form definition', 'filemaker-forms')} value={id} options={options} disabled={!postId} onChange={(canonicalFormId) => setAttributes({ canonicalFormId, formId: 0 })} />
                    <SelectControl label={__('Forms per page', 'filemaker-forms')} value={page.perPage} options={[1, 5, 10, 20].map((value) => ({ value, label: String(value) }))} onChange={(value) => page.setPerPage(Number(value))} />
                    <Button variant="secondary" onClick={refresh} disabled={!postId || page.busy || current.status === 'loading'}>{__('Refresh', 'filemaker-forms')}</Button>
                    {' '}
                    <Button variant="secondary" onClick={insert} disabled={ !form || current.status !== 'ready' || tree.nested || placementError || placement?.nestedForms > 0 || placement?.unsupported.length > 0 }>
                        {__('Insert all inputs', 'filemaker-forms')}
                    </Button>
                    {page.next_after && (
                        <p><Button variant="secondary" onClick={() => { void page.more(); }} disabled={page.busy}>{__('Load more forms', 'filemaker-forms')}</Button></p>
                    )}
                    {form && (
                        <div>
                            <p>{__('Revision:', 'filemaker-forms')} {form.revision}</p>
                            <p>{__('State:', 'filemaker-forms')} {stateLabels[form.state]}</p>
                            <details>
                                <summary>{__('Technical details', 'filemaker-forms')}</summary>
                                <code dir="ltr">{form.id}</code>
                            </details>
                        </div>
                    )}
                </PanelBody>
            </InspectorControls>
            {form && (<Notice status={form.submission_available ? 'info' : 'warning'} isDismissible={false}>
                {form.submission_available ? __('This form has an available submission destination.', 'filemaker-forms') : form.submission_reason || __('Submission is currently unavailable.', 'filemaker-forms')}
            </Notice>)}
            {!postId && (
                <Notice status="warning" isDismissible={false}>{__('Open this block in an editable post or page.', 'filemaker-forms')}</Notice>
            )}
            {id && !isCanonicalUuid(id) && (
                <Notice status="error" isDismissible={false}>{__('The saved form reference is invalid. Select a valid form.', 'filemaker-forms')}</Notice>
            )}
            {(page.busy || current.status === 'loading') && <Spinner/>}
            {page.error && (
                <Notice status="error" isDismissible={false}>{editorError(page.error)}</Notice>
            )}
            {current.error && (
                <Notice status="error" isDismissible={false}>{editorError(current.error)}</Notice>
            )}
            {postId > 0 && !page.busy && !page.error && page.items.length === 0 && (
                <Notice status="info" isDismissible={false}>{__('No forms were found. Create or synchronize a form under Settings → FileMaker Forms → Sync forms.', 'filemaker-forms')}</Notice>
            )}
            {(tree.nested || placement?.nestedForms > 0) && (
                <Notice status="error" isDismissible={false}>{__('Forms cannot be nested inside another form.', 'filemaker-forms')}</Notice>
            )}
            {placementError && (
                <Notice status="error" isDismissible={false}>{__('This block structure cannot be inspected. Simplify its nesting before continuing.', 'filemaker-forms')}</Notice>
            )}
            {placement && Object.keys(placementLabels).map((kind) => placement[kind].length > 0 && (
                    <Notice key={kind} status="warning" isDismissible={false}>{placementLabels[kind]}{' '} {placement[kind].join(', ')}</Notice>
            ))}
            {placement?.unassigned > 0 && (
                <Notice status="warning" isDismissible={false}>{__('Some input blocks have no selected field.', 'filemaker-forms')}</Notice>
            )}
            {placement?.unsupported.length > 0 && (
                <Notice status="error" isDismissible={false}>{__('Unsupported layout blocks:', 'filemaker-forms')}{' '} {placement.unsupported.join(', ')}</Notice>
            )}
            <InnerBlocks renderAppender={ isCanonicalUuid(id) ? InnerBlocks.ButtonBlockAppender : false } />
        </div>
    );
}