import Controller, { inject as controller } from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { debug } from '@ember/debug';

export default class OperationsOrdersIndexNewController extends Controller {
    @controller('operations.orders.index') index;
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
    get actionButtons() {
        return [
            {
                text: this.intl.t('common.import'),
                icon: 'upload',
                type: this.canvasShell.isCanvas ? undefined : 'magic',
                onClick: () => this.orderImport.promptImport(this.order),
            },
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

            // Order creation completed
            yield this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', createdOrder);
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
        this.index.changeLayout('map');
    }

    reset() {
        this.order = this.orderCreation.newOrder();
    }
}
