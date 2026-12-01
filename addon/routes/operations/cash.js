import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * Operations › Cash: the depot's cash desk, where drivers hand in cash on delivery.
 */
export default class OperationsCashRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    beforeModel() {
        if (this.abilities.cannot('fleet-ops list order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }
}
