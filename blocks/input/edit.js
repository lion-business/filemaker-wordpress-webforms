import LegacyEdit from './legacy-edit';
import CanonicalEdit from './canonical-edit';
import { formReference } from '../shared/editor-placement.js';

export default function Edit(props) {
    const reference = formReference({ formId: props.context?.['filemaker/formId'], canonicalFormId: props.context?.['filemaker/canonicalFormId'] });

    return reference.mode === 'legacy' ? <LegacyEdit {...props}/> : <CanonicalEdit {...props}/>;
}