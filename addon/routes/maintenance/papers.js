import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class MaintenancePapersRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    queryParams = {
        filter: { refreshModel: false },
        query: { refreshModel: false },
        page: { refreshModel: false },
    };

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view vehicle')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }
}
