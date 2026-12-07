import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The maintenance section has no landing page of its own: send its index to the section's first page. */
export default class MaintenanceIndexRoute extends Route {
    @service hostRouter;

    beforeModel() {
        return this.hostRouter.replaceWith('console.fleet-ops.maintenance.inspection-forms');
    }
}
