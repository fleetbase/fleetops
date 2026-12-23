import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import cachedRecord from '../../../../utils/cached-record';

export default class MaintenanceMaintenancesIndexDetailsRoute extends Route {
    @service store;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    @action error(error) {
        this.notifications.serverError(error);
        if (typeof error.message === 'string' && error.message.endsWith('not found')) {
            return this.hostRouter.transitionTo('console.fleet-ops.maintenance.maintenances.index');
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view maintenance')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.maintenance.maintenances.index');
        }
    }

    model({ public_id }) {
        return cachedRecord(this.store, 'maintenance', public_id, () => this.store.findRecord('maintenance', public_id));
    }
}
