import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ManagementCustomersRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    /** A customer is a contact of type `customer`, read from the contacts API, so `contact` permissions guard this page. */
    beforeModel() {
        if (this.abilities.cannot('fleet-ops list contact')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }
}
