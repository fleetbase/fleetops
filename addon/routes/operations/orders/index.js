import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class OperationsOrdersIndexRoute extends Route {
    @service store;
    @service geofence;

    queryParams = {
        page: { refreshModel: true },
        limit: { refreshModel: true },
        sort: { refreshModel: true },
        query: { refreshModel: true },
        status: { refreshModel: true },
        public_id: { refreshModel: true },
        internal_id: { refreshModel: true },
        payload: { refreshModel: true },
        tracking: { refreshModel: true },
        facilitator: { refreshModel: true },
        driver: { refreshModel: true },
        vehicle: { refreshModel: true },
        customer: { refreshModel: true },
        pickup: { refreshModel: true },
        dropoff: { refreshModel: true },
        created_at: { refreshModel: true },
        updated_at: { refreshModel: true },
        scheduled_at: { refreshModel: true },
        without_driver: { refreshModel: true },
        bulk_query: { refreshModel: true },
        after: { refreshModel: true },
        before: { refreshModel: true },
        type: { refreshModel: true },
        layout: { refreshModel: false },
    };

    model(params) {
        return this.store.query('order', params);
    }

    setupController(controller) {
        super.setupController(...arguments);
        controller.syncCanvas?.();
        // The company's order events, once the console is signed in (A-11: the controller
        // used to subscribe in its constructor, which can run before the auth check).
        controller.orderSocketEvents?.startCompany();
    }

    deactivate() {
        super.deactivate(...arguments);
        this.controllerFor('operations.orders.index').releaseCanvas?.();
        this.geofence.cancelDrawing();
    }
}
