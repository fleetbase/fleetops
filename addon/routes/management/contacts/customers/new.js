import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import redirectToCustomers from '../../../../utils/customers-redirect';

export default class ManagementContactsCustomersNewRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        return redirectToCustomers(this.hostRouter, transition, 'new');
    }
}
