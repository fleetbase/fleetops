import OrderFormDetailsComponent from './details';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';
import { podOptions } from '../../../utils/fleet-ops-options';
import { ALL_PARTS, copiedMeta, copiedOptions } from '../../../utils/copy-order';
import { hasCustomerPerStop, setOrderCustomer, stopCustomers } from '../../../utils/order-customers';

/**
 * F1 · Who the order is for and how it is handled: customer, type, facilitator, the ad hoc,
 * proof and dispatch switches.
 *
 * - `@onCustomFieldsReady(manager)`, `@onUseOrder(order, parts)`: copy another order's stops and items
 * - `@isDispatched`, `@onToggleDispatch`
 * - of an order being edited: `@was`, its changes by their key; `@typeLock`, why its type stays;
 *   `@loadCustomFields(orderConfig)`
 */
export default class OrderFormCanvasOrderComponent extends OrderFormDetailsComponent {
    @service intl;
    @service modalsManager;
    @service notifications;
    @service carrierDispatch;
    @tracked lastOrder = null;

    /** The carrier chosen for the order: it is the one who carries it, so nobody else is picked. */
    get carrier() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get customers() {
        return stopCustomers(this.args.resource).map((entry, index) => ({ ...entry, name: entry.customer?.name ?? 'Customer', count: entry.stops.length, tone: index % 5 }));
    }

    get hasCustomerPerStop() {
        return hasCustomerPerStop(this.args.resource);
    }

    get lastOrderLine() {
        const order = this.lastOrder;
        const created = order?.scheduled_at ?? order?.created_at;
        return created ? format(new Date(created), 'EEE d MMM') : null;
    }

    @action selectCustomer(model) {
        setOrderCustomer(this.args.resource, model);
        this.lastOrder = null;
        if (model) {
            this.findLastOrder.perform(model);
        }
    }

    /** Another order to start from, and what of it to take. */
    @action openCopy() {
        this.modalsManager.show('modals/copy-order', {
            title: 'Copy from an order',
            modalClass: 'modal-lg',
            acceptButtonText: 'Copy to this order',
            acceptButtonIcon: 'copy',
            acceptButtonDisabled: true,
            customer: this.args.resource.customer,
            parts: ALL_PARTS,
            selected: null,
            confirm: async (modal) => {
                modal.startLoading();
                if (await this.copyOrder(modal.getOption('selected'), modal.getOption('parts'))) {
                    modal.done();
                } else {
                    modal.stopLoading();
                }
            },
        });
    }

    /** What the order holds is replaced only by the parts taken. */
    @action async copyOrder(order, parts = ['stops', 'items']) {
        const { resource } = this.args;
        const takes = (part) => parts.includes(part);
        try {
            const other = await this.store.findRecord('order', order.id, { reload: true });
            if (takes('type')) {
                const config = [...(this.orderConfigActions.allOrderConfigs ?? [])].find(({ id }) => id === other.order_config_uuid);
                if (config && !this.orderTypeLocked) {
                    await this.selectOrderConfig.perform(config);
                }
                this.selectFacilitator((await other.facilitator) ?? null);
                resource.setProperties(copiedOptions(other));
            }
            if (takes('customer')) {
                setOrderCustomer(resource, (await other.customer) ?? null);
            }
            if (takes('stops') || takes('items')) {
                await this.args.onUseOrder(other, parts);
            }
            if (takes('notes')) {
                resource.setProperties({ notes: other.notes, meta: copiedMeta(other.meta) });
            }
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    /** Once the rest of the form is there to take its stops. */
    @action start() {
        const from = this.orderCreation.startFrom;
        if (from && this.args.resource.isNew) {
            this.orderCreation.startFrom = null;
            // eslint-disable-next-line ember/no-runloop
            next(() => !this.isDestroying && this.copyOrder(from, ALL_PARTS));
        }
    }

    @action useOneCustomer() {
        setOrderCustomer(this.args.resource, this.args.resource.customer);
    }

    /** An order offered to the drivers nearby has no driver of its own yet. */
    @action toggleAdhoc(isOn) {
        super.toggleAdhoc(isOn);
        if (isOn) {
            this.args.resource.setProperties({ driver_assigned: null, vehicle_assigned: null });
        }
    }

    /** The usual one first. */
    get proofMethods() {
        const order = ['photo', 'signature', 'scan', 'sms'];
        return [...podOptions].sort((a, b) => order.indexOf(a.value) - order.indexOf(b.value));
    }

    @action setProofMethod(method) {
        this.args.resource.pod_method = method;
    }

    get adhocChoices() {
        return this.adhocStrategyOptions.map((option) => ({
            ...option,
            description: option.name ? option.description : 'As set for this order type, or in Settings, Dispatch.',
            isOn: option.name === this.adhocStrategy,
        }));
    }

    get adhocChoice() {
        return this.adhocChoices.find(({ isOn }) => isOn) ?? null;
    }

    /** What the customer had last, to start from. Nothing is said when it cannot be read. */
    @task({ restartable: true }) *findLastOrder(customer) {
        try {
            const orders = yield this.store.query('order', { customer: customer.uuid ?? customer.id, sort: '-created_at', limit: 1 });
            this.lastOrder = orders?.[0] ?? orders?.objectAt?.(0) ?? null;
        } catch {
            this.lastOrder = null;
        }
    }
}
