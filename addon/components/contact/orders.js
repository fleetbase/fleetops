import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const PAGE_SIZE = 25;

/**
 * The Orders tab of a customer (`@role="customer"`, orders placed for them) or a contact
 * (`@role="facilitator"`, orders they handle): the open ones or all of them, newest first.
 */
export default class ContactOrdersComponent extends Component {
    @service abilities;
    @service contactSummary;
    @service customerActions;
    @service orderActions;
    @service store;
    @tracked isOpenOnly = false;
    @tracked orders = [];
    @tracked page = 1;
    @tracked lastPage = 1;

    constructor() {
        super(...arguments);
        this.loadOrders.perform(1);
    }

    get role() {
        return this.args.role ?? (this.args.resource?.type === 'customer' ? 'customer' : 'facilitator');
    }

    get summary() {
        return this.contactSummary.orders(this.args.resource, this.role);
    }

    get hasMore() {
        return this.page < this.lastPage;
    }

    get canCreateOrder() {
        return this.role === 'customer' && this.abilities.can('fleet-ops create order');
    }

    @action show(isOpenOnly) {
        if (this.isOpenOnly === isOpenOnly) {
            return;
        }

        this.isOpenOnly = isOpenOnly;
        this.loadOrders.perform(1);
    }

    @action loadMore() {
        this.loadOrders.perform(this.page + 1);
    }

    @action reload() {
        this.orders = [];
        this.loadOrders.perform(1);
    }

    @action openOrder(order) {
        this.orderActions.transition.view(order);
    }

    @action createOrder() {
        this.customerActions.createOrder(this.args.resource);
    }

    @task({ restartable: true }) *loadOrders(page) {
        const id = this.args.resource?.id;
        if (!id) {
            return;
        }

        const orders = yield this.store.query('order', { [this.role]: id, ...(this.isOpenOnly ? { open: 1 } : {}), limit: PAGE_SIZE, page, sort: '-created_at' });
        this.orders = page === 1 ? orders.slice() : [...this.orders, ...orders.slice()];
        this.page = page;
        this.lastPage = orders.meta?.last_page ?? page;
    }
}
