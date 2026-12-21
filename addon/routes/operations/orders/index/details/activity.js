import Route from '@ember/routing/route';

/** K1: the order's activity feed. Loads its status history when the order came without it. */
export default class OperationsOrdersIndexDetailsActivityRoute extends Route {
    model() {
        return this.modelFor('operations.orders.index.details');
    }

    afterModel(order) {
        if (order && !order.has_tracking_statuses && typeof order.loadTrackingActivity === 'function') {
            return order.loadTrackingActivity().catch(() => null);
        }
    }

    setupController() {
        super.setupController(...arguments);
        // Beside the order: the breadcrumb and the window still say which order.
        this.controllerFor('operations.orders.index.details').syncCanvasContext?.();
    }
}
