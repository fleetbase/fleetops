import Component from '@glimmer/component';
import { placeLabel } from '../../utils/marker-card-content';

export default class PlaceDetailsComponent extends Component {
    /** On its own map a place says only what it is: everything else is beside it. */
    get label() {
        return placeLabel(this.args.resource);
    }
}
