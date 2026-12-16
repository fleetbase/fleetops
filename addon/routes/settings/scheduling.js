import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class SettingsSchedulingRoute extends Route {
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    beforeModel() {
        if (this.abilities.cannot('fleet-ops view scheduling-settings')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops');
        }
    }

    /**
     * The settings and templates load when the page opens, not when its controller is built
     * (A-11: that can be before the auth check, e.g. reloading after signing out).
     */
    setupController(controller) {
        super.setupController(...arguments);
        controller.getSettings.perform();
        controller.loadTemplates.perform();
    }
}
