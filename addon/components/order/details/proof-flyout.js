import OrderDetailsDocumentsComponent from './documents';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';
import { proofTiles, proofsToCome } from '../../../utils/order-details';

/** An order's proof of delivery and its files; files dropped on it are uploaded. */
export default class OrderDetailsProofFlyoutComponent extends OrderDetailsDocumentsComponent {
    /** Each with the number of its stop, in the order of the stops; those of the whole order last. */
    get tiles() {
        return proofTiles(this.args.order, this.args.stops, this.args.proofs);
    }

    get toCome() {
        return this.args.isClosed ? null : proofsToCome(this.args.order, this.args.stops);
    }

    iconFor(file) {
        return isImageFile(file) ? 'camera' : 'file-lines';
    }
}
