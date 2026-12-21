import OrderDetailsDocumentsComponent from './documents';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';
import { proofsAt, proofsToCome, proofTile } from '../../../utils/order-details';

const imageOf = (code) => (code ? (String(code).startsWith('data:') ? code : `data:image/png;base64,${code}`) : null);

/** An order's proof of delivery, its label and its files; files dropped on it are uploaded. */
export default class OrderDetailsProofFlyoutComponent extends OrderDetailsDocumentsComponent {
    @service orderActions;

    /** Each with the number of its stop, in the order of the stops; those of the whole order last. */
    get tiles() {
        const { order, stops, proofs } = this.args;
        const seen = new Set();
        const several = stops.some(({ role }) => role === 'waypoint');
        const tiles = stops.flatMap((stop) =>
            proofsAt(stop, order, proofs)
                .filter((proof) => !seen.has(proof))
                .map((proof) => {
                    seen.add(proof);
                    return { ...proofTile(proof), stop: several ? stop.label : null };
                })
        );
        return [...tiles, ...proofs.filter((proof) => !seen.has(proof)).map(proofTile)];
    }

    get toCome() {
        return this.args.isClosed ? null : proofsToCome(this.args.order, this.args.stops);
    }

    get qrCode() {
        const { order } = this.args;
        return imageOf(order.tracking_number?.qr_code ?? order.qr_code);
    }

    get barcode() {
        const { order } = this.args;
        return imageOf(order.tracking_number?.barcode ?? order.barcode);
    }

    iconFor(file) {
        return isImageFile(file) ? 'camera' : 'file-lines';
    }

    @action viewLabel() {
        this.orderActions.viewLabel(this.args.order);
    }
}
