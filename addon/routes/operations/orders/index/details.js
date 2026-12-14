import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { ORDERS_INDEX_ROUTE } from '../../../../utils/orders-canvas-context';
import cachedRecord from '../../../../utils/cached-record';

export default class OperationsOrdersIndexDetailsRoute extends Route {
    @service notifications;
    @service store;
    @service hostRouter;
    @service orderSocketEvents;
    @service mapManager;
    @service abilities;
    @service intl;
    @service sidebar;
    @service canvasShell;

    @action willTransition(transition) {
        const fromName = transition.from?.name;
        const toName = transition.to?.name;
        const orderDetailsRoute = 'console.fleet-ops.operations.orders.index.details';
        const isRefreshWithinSameDetailsRoute = fromName?.startsWith(orderDetailsRoute) && toName?.startsWith(orderDetailsRoute) && fromName === toName;

        if (isRefreshWithinSameDetailsRoute) {
            return true;
        }

        // only cleanup when leaving the order details route tree entirely
        const isLeavingOrderDetails = fromName?.startsWith(orderDetailsRoute) && !toName?.startsWith(orderDetailsRoute);
        if (isLeavingOrderDetails) {
            const controller = this.controllerFor('operations.orders.index.details');
            controller.teardownRealtime();
            controller.teardownRoutingControls();
        }

        return true;
    }

    @action error(error) {
        this.notifications.serverError(error);
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
    }

    activate() {
        this.sidebar.hide();
    }

    deactivate(transition) {
        this.sidebar.show();

        // Back on the orders index: its crumbs and chips replace the order's.
        // Leaving the orders pages altogether, the next page sets its own.
        // The leaf is `…orders.index.index` when the sheet closes, so match the index's subtree.
        const toName = transition?.to?.name ?? '';
        if (toName === ORDERS_INDEX_ROUTE || toName.startsWith(`${ORDERS_INDEX_ROUTE}.`)) {
            this.controllerFor('operations.orders.index').syncCanvas?.();
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }
    }

    model({ public_id }) {
        return cachedRecord(this.store, 'order', public_id, () => this.loadOrder(public_id));
    }

    loadOrder(public_id) {
        return this.store.queryRecord('order', {
            public_id,
            single: true,
            with: [
                'payload',
                'driverAssigned',
                'vehicleAssigned',
                'orderConfig',
                'customer',
                'facilitator',
                'trackingStatuses',
                'trackingNumber',
                'purchaseRate',
                'purchaseRate.serviceQuote',
                'purchaseRate.serviceQuote.items',
                'comments',
                'files',
            ],
        });
    }

    async setupController(controller, model) {
        super.setupController(...arguments);

        // Opened from another tab (the table, the board): the order opens on the home tab's map.
        if (controller.index?.moveOrderHome?.(model)) {
            return;
        }

        // Change layout to map
        controller.index?.changeLayout?.('map');

        // Canvas layout: Fleet-Ops › Orders › <order>, with its status chips.
        controller.syncCanvasContext();

        // load activity and reload order if lightweight payload
        await model.loadTrackingActivity();
        if (model.meta?._index_resource) {
            await model.reload();
        }

        await controller.setupDetailsSession();
    }
}
