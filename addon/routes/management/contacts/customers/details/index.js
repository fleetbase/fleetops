import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import redirectToCustomers, { customerId } from '../../../../../utils/customers-redirect';

export default class ManagementContactsCustomersDetailsIndexRoute extends Route {
    @service hostRouter;

    beforeModel(transition) {
        return redirectToCustomers(this.hostRouter, transition, 'details', customerId(this.modelFor('management.contacts.customers.details')));
    }
}
