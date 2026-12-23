import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import cachedRecord from '../../../../utils/cached-record';

export default class ManagementCustomersIndexDetailsRoute extends Route {
    @service store;
    @service contactSummary;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    @action error(error) {
        this.notifications.serverError(error);
        if (typeof error.message === 'string' && error.message.endsWith('not found')) {
            return this.hostRouter.transitionTo('console.fleet-ops.management.customers.index');
        }
    }

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view contact')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.management.customers.index');
        }
    }

    model({ public_id }) {
        return cachedRecord(this.store, 'contact', public_id, () => this.store.findRecord('contact', public_id));
    }

    // Opened again: its orders and other figures may have changed since.
    setupController(controller, model) {
        super.setupController(...arguments);
        this.contactSummary.refresh(model);
    }
}
