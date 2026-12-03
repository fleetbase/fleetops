import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * Analytics › Delivery attempts: a report on failed deliveries across the organisation's orders.
 */
export default class AnalyticsDeliveryAttemptsRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view analytics')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }
}
