import Route from '@ember/routing/route';

/** Only hands the id to its children, which redirect (see `utils/customers-redirect`). */
export default class ManagementContactsCustomersDetailsRoute extends Route {
    model({ public_id }) {
        return { public_id };
    }
}
