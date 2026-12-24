import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * OperationsSchedulerIndexRoute
 *
 * Responsibilities:
 *   1. Access control — redirect if the user cannot list orders.
 *   2. Initial data loading — fetch active orders and drivers in parallel.
 *   3. Socket subscription lifecycle — delegate to the controller.
 *
 * All post-load logic (filtering, event mapping, conflict detection) lives
 * in the controller and the SchedulingService.
 */
export default class OperationsSchedulerIndexRoute extends Route {
    @service store;
    @service abilities;
    @service hostRouter;

    beforeModel() {
        if (this.abilities.cannot('fleet-ops list order')) {
            return this.hostRouter.transitionTo('console.fleet-ops.index');
        }
    }

    async model() {
        // Load every order that is not finished alongside drivers. An order under
        // way has whatever status its order type gives the step it is at, so the
        // open ones are asked for, not a list of statuses: dispatchers see each
        // driver's full day, for conflict detection and capacity.
        const [orders, drivers] = await Promise.all([
            this.store.query('order', {
                open: 1,
                with: ['payload', 'driverAssigned.vehicle'],
                limit: 500,
            }),
            this.store.query('driver', {
                with: ['currentShift'],
                limit: 200,
                compact: 1,
            }),
        ]);

        return { orders, drivers };
    }

    setupController(controller, model) {
        super.setupController(controller, model);

        // Set drivers on the controller so the resource timeline can render them.
        // Orders are read reactively from the Ember Data store via computed getters,
        // so we do not need to set them explicitly here.
        controller.set('drivers', model.drivers.toArray());

        // Initialise viewDate to the current UTC instant.
        // @event-calendar/core applies timezoneOffsetMins internally so the
        // calendar opens on the correct company-local day automatically.
        controller.set('viewDate', new Date());

        // Open SocketCluster subscriptions for real-time calendar updates.
        controller.subscribeToRealTimeUpdates();
    }

    resetController(controller) {
        // Close the board's own socket channels when the dispatcher navigates away
        // to prevent memory leaks and stale event handlers.
        controller.unsubscribeFromRealTimeUpdates();
        controller.closeOrderSheet();
    }
}
