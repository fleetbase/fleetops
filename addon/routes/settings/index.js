import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The settings section has no landing page of its own: send its index to the section's first page. */
export default class SettingsIndexRoute extends Route {
    @service hostRouter;

    beforeModel() {
        return this.hostRouter.replaceWith('console.fleet-ops.settings.navigator-app');
    }
}
