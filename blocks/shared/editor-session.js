import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { createEditorCatalogueClient, isCanonicalUuid } from './editor-catalogue.js';
import { createCataloguePager, createFormResource } from './editor-resources.js';

const client = createEditorCatalogueClient(apiFetch);
export const forms = createFormResource(client);
const validPost = (id) => Number.isSafeInteger(id) && id > 0;

export function useEditorPostId() {
    return useSelect((select) => {
        const editor = select('core/editor');
        const id = editor?.getCurrentPostId?.();

        return validPost(id) ? id : 0;
    }, []);
}

export function useCanonicalForm(postId, id) {
    const key = `${postId}:${id}`;
    const empty = { key, status: 'idle', data: null, error: null };
    const [state, setState] = useState(empty);

    useEffect(() => {
        if (!validPost(postId) || !isCanonicalUuid(id)) {
            return undefined;
        }

        return forms.subscribe(postId, id, setState);
    }, [postId, id]);

    return validPost(postId) && isCanonicalUuid(id) && state.key === key ? state : empty;
}

export function useCataloguePage(postId) {
    const [perPage, setPerPage] = useState(20);
    const pager = useMemo(() => createCataloguePager(client), []);
    const [state, setState] = useState({ postId: 0, items: [], next_after: null, busy: false, error: null });

    useEffect(() => {
        const unsubscribe = pager.subscribe(setState);

        if (validPost(postId)) {
            void pager.reset(postId, perPage);
        }

        return () => {
            unsubscribe();
            pager.dispose();
        };
    }, [pager, postId, perPage]);

    return {
        ...(state.postId === postId ? state : { postId, items: [], next_after: null, busy: validPost(postId), error: null }),
        perPage,
        setPerPage,
        refresh: () => pager.reset(postId, perPage),
        more: () => pager.more(),
    };
}

export function editorError(code) {
    switch (code) {
        case 'EDITOR_ACCESS_DENIED': return __('Access expired or is not permitted. Reload the editor and sign in if needed.', 'filemaker-forms');
        case 'EDITOR_FORM_UNAVAILABLE': return __('The selected form is unavailable. Its saved reference has been preserved.', 'filemaker-forms');
        case 'EDITOR_PAGE_TOO_LARGE': return __('The catalogue page is too large. Reduce the page size before retrying.', 'filemaker-forms');
        case 'EDITOR_RESPONSE_INVALID': return __('The server returned an invalid form definition.', 'filemaker-forms');
        default: return __('Forms could not be loaded. Use Refresh to try again.', 'filemaker-forms');
    }
}