import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import cachedRecord from '../../../../utils/cached-record';

export default class MaintenanceEquipmentIndexDetailsRoute extends Route {
    @service store;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    @action error(error) {
        this.notifications.serverError(error);
        if (typeof error.message === 'string' && error.message.endsWith('not found')) {
            return this.hostRouter.transitionTo('console.fleet-ops.maintenance.equipment.index');
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view equipment')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.maintenance.equipment.index');
        }
    }

    model({ public_id }) {
        return cachedRecord(this.store, 'equipment', public_id, () => this.store.findRecord('equipment', public_id));
    }
}
