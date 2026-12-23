import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/** The management section has no landing page of its own: send its index to the section's first page. */
export default class ManagementIndexRoute extends Route {
    @service hostRouter;

    beforeModel() {
        return this.hostRouter.replaceWith('console.fleet-ops.management.drivers');
    }
}
