import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/** What the settings sheet changes on a connection; Cancel puts these back. */
export const FUEL_INTEGRATION_EDITABLE = ['name', 'environment', 'credentials', 'sync_settings'];

export default class ConnectivityFuelProvidersIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;

    /** The connection as it was when the sheet opened (the route sets it). */
    snapshot = null;

    @task *save(connection) {
        try {
            yield connection.save();
            this.snapshot = null;
            yield this.hostRouter.refresh();
            yield this.hostRouter.transitionTo('console.fleet-ops.connectivity.fuel-providers.details', connection);
            this.notifications.success('Fuel integration settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action view() {
        return this.hostRouter.transitionTo('console.fleet-ops.connectivity.fuel-providers.details', this.model);
    }

    /** Closes the sheet over the hub, leaving the connection as it was. */
    @action cancel() {
        if (this.snapshot && this.model && !this.model.isDestroyed) {
            this.model.setProperties(this.snapshot);
        }
        this.snapshot = null;
        return this.hostRouter.transitionTo('console.fleet-ops.connectivity.fuel-providers.index');
    }
}
