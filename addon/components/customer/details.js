import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { lastSignIn } from '../contact/login-access';

/**
 * A customer's overview: what is open, where they are and whether they can sign in.
 *
 * Other extensions add to it through registries, each given `@resource`:
 * - `fleet-ops:component:customer:details:stats`, a `fleetops-stat` beside the others
 * - `fleet-ops:component:customer:details:overview`, a `fleetops-facts-block` after the orders
 */
export default class CustomerDetailsComponent extends Component {
    @service contactSummary;
    @service customerActions;
    @service placeActions;

    get orders() {
        return this.contactSummary.orders(this.args.resource, 'customer');
    }

    /** The primary address first, then the ones saved to the customer. */
    get addresses() {
        const customer = this.args.resource;
        const primary = customer?.belongsTo?.('place').value() ?? null;
        const saved = (customer?.hasMany?.('places').value() ?? []).filter((place) => place.id !== primary?.id);

        return [...(primary ? [{ place: primary, isPrimary: true }] : []), ...saved.map((place) => ({ place, isPrimary: false }))];
    }

    get lastSignIn() {
        return lastSignIn(this.args.resource);
    }

    /** On the Customers page the form is its own page; in a panel over another page it opens over the panel. */
    @action edit() {
        const onCustomers = String(this.customerActions.hostRouter?.currentRouteName ?? '').includes('management.customers');
        if (onCustomers) {
            this.customerActions.transition.edit(this.args.resource);
        } else {
            this.customerActions.panel.edit(this.args.resource);
        }
    }

    @action addAddress() {
        this.customerActions.addAddress(this.args.resource);
    }

    @action openPlace(place) {
        this.placeActions.modal.view(place);
    }
}
