import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import consoleRouter from '../../utils/console-router';

/** The overview's block of a customer's or contact's open orders, with a way to all of them. */
export default class ContactOpenOrdersComponent extends Component {
    @service contactSummary;
    /** Wherever this is rendered: in the engine, or in a panel the console renders. */
    get hostRouter() {
        return consoleRouter(this);
    }
    @service orderActions;

    get isCustomer() {
        return this.args.resource?.type === 'customer';
    }

    get summary() {
        return this.contactSummary.orders(this.args.resource, this.isCustomer ? 'customer' : 'facilitator');
    }

    get isAllowed() {
        return this.contactSummary.canListOrders;
    }

    @action openOrder(order) {
        this.orderActions.transition.view(order);
    }

    @action openAll() {
        this.hostRouter.transitionTo(`console.fleet-ops.management.${this.isCustomer ? 'customers' : 'contacts'}.index.details.orders`, this.args.resource.public_id);
    }
}
