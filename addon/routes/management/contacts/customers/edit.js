import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import redirectToCustomers, { customerId } from '../../../../utils/customers-redirect';

export default class ManagementContactsCustomersEditRoute extends Route {
    @service hostRouter;

    model({ public_id }) {
        return { public_id };
    }

    redirect(model, transition) {
        return redirectToCustomers(this.hostRouter, transition, 'edit', customerId(model));
    }
}
