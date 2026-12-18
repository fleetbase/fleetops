import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import redirectToCustomers, { customerId } from '../../../../../utils/customers-redirect';

export default class ManagementContactsCustomersDetailsVirtualRoute extends Route {
    @service hostRouter;

    model({ slug }) {
        return { slug };
    }

    redirect({ slug }, transition) {
        return redirectToCustomers(this.hostRouter, transition, 'details.virtual', customerId(this.modelFor('management.contacts.customers.details')), slug);
    }
}
