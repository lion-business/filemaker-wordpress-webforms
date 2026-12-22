import LegacyEdit from './legacy-edit';
import CanonicalEdit from './canonical-edit';
import { formReference } from '../shared/editor-placement.js';

export default function Edit(props) {
    return formReference(props.attributes).mode === 'legacy' ? <LegacyEdit {...props}/> : <CanonicalEdit {...props} />;
}