import Route from '@ember/routing/route';

export default class OperationsOrdersIndexDetailsIndexRoute extends Route {
    setupController() {
        super.setupController(...arguments);
        // Back from a page opened beside the order.
        this.controllerFor('operations.orders.index.details').syncCanvasContext?.();
    }
}
