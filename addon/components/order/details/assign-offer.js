import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { rawTimeout, task } from 'ember-concurrency';
import { driverRow } from '../../../utils/assign-candidates';
import { initials } from '../../../utils/order-dispatch';
import CandidateLayer from '../../../utils/candidate-layer';

const REACHES = [3000, 5000, 8000, 15000];
const ORDINALS = ['1st', '2nd', '3rd'];
const SWITCH_MS = 150;

/**
 * `Order::Details::AssignOffer`: offers the order to the drivers near its first stop; the first
 * to accept has it. Who would be asked is what the server would ask, for the distance chosen.
 * Offering dispatches the order, as an offer goes to drivers' phones at once.
 *
 * @arg order
 * @arg controller
 * @arg onBack Back to the drivers
 * @arg onClose
 */
export default class OrderDetailsAssignOfferComponent extends Component {
    @service fetch;
    @service mapManager;
    @service notifications;
    @service orderActions;
    @tracked metres = this.args.order.adhoc_distance || 5000;
    @tracked strategy = this.args.order.adhoc_strategy || null;
    @tracked strategies = [];
    @tracked rows = null;
    @tracked needs = {};

    #layer = new CandidateLayer(this.mapManager, this.args.controller);

    constructor() {
        super(...arguments);
        this.loadStrategies.perform();
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.#layer.clear();
    }

    get reaches() {
        return [...new Set([...REACHES, Number(this.metres)])].sort((a, b) => a - b).map((metres) => ({ metres, label: `${metres / 1000} km`, isOn: metres === Number(this.metres) }));
    }

    get ways() {
        return this.strategies.map((way) => ({ ...way, isOn: way.name === this.strategy }));
    }

    get way() {
        return this.ways.find(({ isOn }) => isOn) ?? null;
    }

    get isInTurn() {
        return this.strategy === 'sequential';
    }

    get drivers() {
        return (this.rows ?? []).map((row, index) => ({ ...row, initials: initials(row.name), place: this.isInTurn ? (ORDINALS[index] ?? `${index + 1}th`) : null }));
    }

    get canOffer() {
        return this.drivers.length > 0 && !this.load.isRunning;
    }

    get offerLabel() {
        const { length } = this.drivers;
        return length ? `Offer to ${length} ${length === 1 ? 'driver' : 'drivers'}` : 'Offer';
    }

    @action setMetres(metres) {
        this.metres = metres;
        this.load.perform(SWITCH_MS);
    }

    @action setStrategy(name) {
        this.strategy = name;
    }

    @task *loadStrategies() {
        try {
            const { strategies } = yield this.fetch.get('fleet-ops/settings/adhoc-dispatch-strategies');
            this.strategies = strategies ?? [];
        } catch {
            this.strategies = [];
        }
    }

    @task({ restartable: true }) *load(wait = 0) {
        if (wait) {
            yield rawTimeout(wait);
        }
        try {
            const { needs, candidates } = yield this.fetch.get(`orders/${this.args.order.id}/candidates`, { for: 'offer', distance: this.metres });
            this.needs = needs ?? {};
            this.strategy ??= this.needs.strategy ?? null;
            this.rows = candidates.map((candidate) => driverRow(candidate, this.needs));
            this.#layer.draw(this.rows, null, this.needs.start);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *offer() {
        const { order } = this.args;
        try {
            yield this.fetch.put(
                `orders/${order.id}`,
                { adhoc: true, adhoc_distance: this.metres, adhoc_strategy: this.strategy },
                { normalizeToEmberData: true, normalizeModelType: 'order' }
            );
            if (order.dispatched) {
                yield this.fetch.post(`orders/${order.id}/offer-again`);
            } else {
                yield this.fetch.patch('orders/dispatch', { order: order.id });
            }
            this.notifications.success(`${order.tracking ?? 'The order'} is offered to drivers nearby.`);
            this.args.onClose();
            this.args.controller?.refresh?.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
