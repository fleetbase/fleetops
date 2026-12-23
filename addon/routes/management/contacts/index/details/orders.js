import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ManagementContactsIndexDetailsOrdersRoute extends Route {
    @service abilities;
    @service hostRouter;
    @service intl;
    @service notifications;

    beforeModel() {
        if (this.abilities.cannot('fleet-ops list order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.management.contacts.index.details', this.modelFor('management.contacts.index.details'));
        }
    }

    model() {
        return this.modelFor('management.contacts.index.details');
    }
}
