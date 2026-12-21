import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { draftAttributes, draftNeeds, kindsFor } from '../../../utils/create-draft';
import { vendorStatuses, vendorTypes } from '../../../utils/fleet-ops-options';

const MOST = 100;

/**
 * A customer, a facilitator or a place made beside the order that needs it. What an order needs
 * comes first; the rest of the record's own form is under "More fields".
 *
 * - `@request`: `{ what, kind, record, saveLabel }`, the draft made by the form
 * - `@onUse(record)`: saved, and as the order's input takes it; `@onClose`
 */
export default class OrderFormCreateFlyoutComponent extends Component {
    @service store;
    @service fetch;
    @service abilities;
    @service currentUser;
    @service notifications;
    @service vendorActions;
    @service carrierDispatch;
    @service hostRouter;
    @service('universe/extension-manager') extensionManager;
    @tracked kind = this.args.request.kind;
    @tracked record = this.args.request.record;
    @tracked isMore = false;
    @tracked carriers = [];
    /** The carrier extensions installed, each with how many accounts it has. */
    @tracked installed = [];
    /** The carrier whose account is being connected, in a sheet over the order. */
    @tracked connecting = null;

    vendorTypes = vendorTypes;
    vendorStatuses = vendorStatuses;

    willDestroy() {
        super.willDestroy(...arguments);
        this.discard(this.record);
    }

    discard(record) {
        if (record?.isNew && !record.isSaving) {
            record.unloadRecord();
        }
    }

    get what() {
        return this.args.request.what;
    }

    get kinds() {
        return kindsFor(this.what, (permission) => this.abilities.can(permission));
    }

    get isCompany() {
        return this.kind === 'company';
    }

    get isPlace() {
        return this.kind === 'place';
    }

    get isCarrier() {
        return this.kind === 'carrier';
    }

    get needs() {
        return this.record ? draftNeeds(this.kind, this.record) : null;
    }

    get moreLine() {
        return { company: 'Type, website, address, ID', person: 'Title, address, photo, ID', place: 'Street, unit, postcode, coordinates' }[this.kind];
    }

    get canWelcome() {
        return this.what === 'customer' && this.kind === 'person' && this.extensionManager.isInstalled('@fleetbase/customer-portal-engine');
    }

    get isWelcomed() {
        return Boolean(this.record?.meta?.customer_portal?.send_welcome_email);
    }

    /** What was typed goes along to the other kind. */
    @action setKind(kind) {
        if (kind === this.kind) {
            return;
        }
        const { record: from } = this;
        const { model } = this.kinds.find(({ key }) => key === kind);
        this.kind = kind;
        this.isMore = false;
        if (!model) {
            this.findCarriers.perform();
            return;
        }
        const kept = { name: from?.name ?? null, phone: from?.phone ?? null, email: from?.email ?? null };
        this.record = this.store.createRecord(model, { ...draftAttributes(this.what, kind), ...kept });
        this.discard(from);
    }

    @action focus(input) {
        input.focus({ preventScroll: true });
    }

    @action toggleMore() {
        this.isMore = !this.isMore;
    }

    @action setPlace(place) {
        this.record.setProperties({ place: place ?? null, place_uuid: place?.id ?? null });
    }

    @action setFrom(key, { target }) {
        this.record.set(key, target.value || null);
    }

    @action toggleWelcome(isOn) {
        const { meta } = this.record;
        this.record.set('meta', { ...meta, customer_portal: { ...meta?.customer_portal, send_welcome_email: isOn } });
    }

    /** An account is connected right here, in a sheet over the order: the order being written stays as it is. */
    @action connectCarrier(carrier) {
        this.connecting = carrier;
    }

    @action closeConnect(saved) {
        this.connecting = null;
        if (saved) {
            this.carrierDispatch.changed();
            this.findCarriers.perform();
        }
    }

    /** Bookings, rules and every account are on the carriers' own page. */
    @action manageCarriers() {
        this.hostRouter.transitionTo('console.fleet-ops.connectivity.carriers');
    }

    @task *addPhoto(file) {
        try {
            yield this.fetch.uploadFile.perform(file, { path: `uploads/${this.currentUser.companyId}/contacts`, type: 'contact_photo' }, (uploaded) =>
                this.record.setProperties({ photo_uuid: uploaded.id, photo_url: uploaded.url, photo: uploaded })
            );
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ restartable: true }) *findCarriers() {
        try {
            const { accounts, carriers } = yield this.carrierDispatch.page();
            this.carriers = (accounts ?? []).filter((account) => account.is_usable);
            this.installed = (carriers ?? []).map((carrier) => ({ ...carrier, accounts: (accounts ?? []).filter((account) => account.carrier === carrier.key).length }));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *save() {
        const { record, what } = this;
        try {
            yield record.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }
        const chosen = what === 'place' ? record : yield this.asChosen(record);
        if (chosen) {
            this.args.onUse(chosen);
        } else {
            this.notifications.info(`${record.name} is saved. Choose it from the list.`);
            this.args.onClose();
        }
    }

    /** The order's inputs take a customer or a facilitator: the same record, by its other name. */
    async asChosen(record) {
        try {
            const found = await this.store.query(this.what, { query: record.name, limit: MOST });
            return [...found].find(({ id, uuid }) => id === record.id || uuid === record.id) ?? null;
        } catch {
            return null;
        }
    }
}
