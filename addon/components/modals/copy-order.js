import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';
import { restartableTask, timeout } from 'ember-concurrency';
import { format } from 'date-fns';
import { COPY_PARTS, copySummary } from '../../utils/copy-order';

const TYPING_MS = 300;
const MOST = 30;

/**
 * Finds an order to start a new one from. The options hold what is chosen: `selected`, the order,
 * and `parts`, what of it to copy (`COPY_PARTS`).
 */
export default class ModalsCopyOrderComponent extends Component {
    @service store;
    @service modalsManager;
    @tracked query = '';
    @tracked orders = [];
    @tracked onlyCustomer = Boolean(this.args.options.customer);
    @tracked hasFailed = false;
    /* The options say it to who opened the dialog; they are not tracked. */
    @tracked selected = null;
    @tracked chosen = this.args.options.parts;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get options() {
        return this.args.options;
    }

    get rows() {
        return this.orders.map((order) => {
            const created = order.scheduled_at ?? order.created_at;
            return { order, ...copySummary(order), date: created ? format(new Date(created), 'd MMM yyyy') : '', isOn: order === this.selected };
        });
    }

    get parts() {
        return COPY_PARTS.map((part) => ({ ...part, isOn: this.chosen.includes(part.key) }));
    }

    @action search({ target }) {
        this.query = target.value;
        this.load.perform(TYPING_MS);
    }

    @action toggleCustomer({ target }) {
        this.onlyCustomer = target.checked;
        this.load.perform();
    }

    @action choose(order) {
        this.selected = order;
        this.#tell();
    }

    @action togglePart(key) {
        this.chosen = this.chosen.includes(key) ? this.chosen.filter((part) => part !== key) : [...this.chosen, key];
        this.#tell();
    }

    #tell() {
        this.modalsManager.setOptions({ selected: this.selected, parts: this.chosen, acceptButtonDisabled: !this.selected || !this.chosen.length });
    }

    @restartableTask *load(wait = 0) {
        if (wait) {
            yield timeout(wait);
        }
        const { customer } = this.options;
        try {
            const orders = yield this.store.query('order', {
                limit: MOST,
                sort: '-created_at',
                ...(this.query.trim() ? { query: this.query.trim() } : {}),
                ...(customer && this.onlyCustomer ? { customer: customer.uuid ?? customer.id } : {}),
            });
            this.hasFailed = false;
            this.orders = isArray(orders) ? [...orders] : (orders?.toArray?.() ?? []);
        } catch {
            this.hasFailed = true;
            this.orders = [];
        }
    }
}
