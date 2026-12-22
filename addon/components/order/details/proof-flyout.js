import OrderDetailsDocumentsComponent from './documents';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';
import { proofSections, proofSubject } from '../../../utils/order-details';
import { PHOTO_TYPES } from '../../../utils/activity-steps';

/**
 * An order's proof of delivery, stop by stop, and its files; files dropped on it are uploaded.
 * Proof can be added to a stop that is done, also when the order is finished: it is marked with
 * who added it and when.
 */
export default class OrderDetailsProofFlyoutComponent extends OrderDetailsDocumentsComponent {
    @service orderActions;
    @tracked addingTo = null;

    photoTypes = PHOTO_TYPES.join(',');

    get proof() {
        return proofSections(this.args.order, this.args.stops, this.args.proofs, this.args.isClosed);
    }

    iconFor(file) {
        return isImageFile(file) ? 'camera' : 'file-lines';
    }

    @task({ enqueue: true }) *addProof(stop, file) {
        if (!PHOTO_TYPES.includes(file.type)) {
            this.notifications.warning('Add a photo: JPG, PNG, GIF or WebP.');
            return;
        }
        this.addingTo = stop.key;
        try {
            yield this.orderActions.uploadProof(this.args.order, proofSubject(stop), file);
            this.notifications.success(`The photo was added to ${stop.name}.`);
            this.args.onChange?.();
        } catch (error) {
            this.notifications.serverError(error);
        } finally {
            this.addingTo = null;
        }
    }
}
