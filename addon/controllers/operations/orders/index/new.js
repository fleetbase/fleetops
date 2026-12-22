import Controller, { inject as controller } from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { debug } from '@ember/debug';
import { carrierMoney } from '../../../../utils/carrier-format';

export default class OperationsOrdersIndexNewController extends Controller {
    @controller('operations.orders.index') index;
    @service carrierDispatch;
    @service loader;
    @service intl;
    @service universe;
    @service notifications;
    @service hostRouter;
    @service placeActions;
    @service customerActions;
    @service vendorActions;
    @service entityActions;
    @service orderImport;
    @service orderCreation;
    @service orderValidation;
    @service events;
    @service sidebar;
    @service canvasShell;
    @service orderPresentation;
    @tracked order;
    @tracked overlay;

    constructor() {
        super(...arguments);
        // The draft is made with the controller, before anything renders: a tracked field's
        // initializer runs on its first read, which is mid-render, and adding a record to the
        // store there would change the order list the map's panels have already read.
        this.order = this.orderCreation.newOrder();
    }

    /** The form on the canvas makes it beside the order and takes it; elsewhere it is a dialog. */
    createBeside(what, actions) {
        if (!this.form?.startCreateFor(what)) {
            actions.modal.create();
        }
    }

    /** action buttons */
    /** The presentation profile of the order type being created, if any: its form is wider and names the sheet. */
    get profile() {
        return this.orderPresentation.profileFor(this.order);
    }

    get sheetWidth() {
        return this.profile ? '720px' : '460px';
    }

    get sheetTitle() {
        return this.profile?.form?.labels?.new ?? 'New order';
    }

    get actionButtons() {
        // Import brings in a file of ordinary orders: an order type with its own form has no use for it.
        const importButton = {
            text: this.intl.t('common.import'),
            icon: 'upload',
            type: this.canvasShell.isCanvas ? undefined : 'magic',
            onClick: () => this.orderImport.promptImport(this.order),
        };
        return [
            ...(this.canvasShell.isCanvas && this.profile ? [] : [importButton]),
            {
                icon: 'ellipsis-h',
                triggerClass: 'hidden md:flex',
                items: [
                    {
                        icon: 'user-plus',
                        text: this.intl.t('order.actions.create-new-customer'),
                        fn: () => this.createBeside('customer', this.customerActions),
                    },
                    {
                        icon: 'truck',
                        text: this.intl.t('order.actions.create-new-facilitator'),
                        fn: () => this.createBeside('facilitator', this.vendorActions),
                    },
                    {
                        icon: 'map-pin',
                        text: this.intl.t('order.actions.create-new-place'),
                        fn: () => this.createBeside('place', this.placeActions),
                    },
                ],
            },
        ];
    }

    @task *save(order) {
        if (this.orderValidation.validationFails(order)) return;

        // Display loader
        this.loader.showLoader('body', { loadingMessage: this.intl.t('common.creating-resource', { resource: this.intl.t('resource.order') }) + '...' });

        try {
            // Trigger creating event
            this.universe.trigger('fleet-ops.order.creating', order);

            // Save custom field values
            if (order.cfManager) {
                const { created: customFieldValues } = yield order.cfManager.saveTo(order);
                order.custom_field_values.pushObjects(customFieldValues);
            }

            // Save order
            const createdOrder = yield order.save();
            this.events.trackResourceCreated(order);

            // Trigger created event
            this.universe.trigger('fleet-ops.order.created', createdOrder);

            // A carrier was chosen instead of a driver: it is booked now that the order exists
            const sent = yield this.carrierDispatch.bookChosen(order, createdOrder);

            // Order creation completed
            yield this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', createdOrder);
            if (sent?.booking) {
                this.notifications.success(`Sent to ${sent.booking.carrier_name}.`);
            } else if (sent?.changed) {
                const rate = sent.changed.offer?.rates?.[0];
                this.notifications.warning(
                    `${sent.choice.carrierName} now asks ${carrierMoney(rate?.amount, rate?.currency)} instead of ${carrierMoney(sent.changed.seen, rate?.currency)}. Nothing was booked: choose a carrier again under Carrier on the order.`
                );
            } else if (sent?.failed) {
                this.notifications.warning(`The order is created, and ${sent.choice.carrierName} could not take it. See Carrier on the order to try again.`);
            }
            this.notifications.success(this.intl.t('common.resource-created-success-name', { resource: this.intl.t('resource.order'), resourceName: createdOrder.tracking }));
        } catch (err) {
            console.error(err);
            debug('Error creating order: ' + err.message);
            this.notifications.serverError(err);
        } finally {
            this.loader.removeLoader();
        }
    }

    @action setup() {
        // Opened in the table's or board's tab (a link, another page): it moves to the home tab's
        // map, where the form belongs; switching the layout here would leave the form behind.
        if (this.index.moveNewOrderHome()) {
            return;
        }
        this.index.changeLayout('map');
    }

    reset() {
        this.order = this.orderCreation.newOrder();
    }
}
