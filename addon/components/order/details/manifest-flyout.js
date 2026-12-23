import Component from '@glimmer/component';
import { cached, tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { A } from '@ember/array';
import { task } from 'ember-concurrency';
import { initials } from '../../../utils/order-dispatch';
import { allowedPosition, candidateRow, dayFrom, dayWord, fitView, stopWords } from '../../../utils/manifest-fit';
import ManifestLayer from '../../../utils/manifest-layer';

const NEW = 'new';

/** The day the order is planned for, never one that is over. */
function firstDay(order) {
    const scheduled = order.scheduled_at ? dayFrom(0, new Date(order.scheduled_at)) : null;
    const today = dayFrom(0);
    return scheduled > today ? scheduled : today;
}

/**
 * `Order::Details::ManifestFlyout`: puts the order into a round that is already planned (Round 4,
 * board 8). Every open manifest of the day, the one it adds least to first; the chosen one opens
 * with the order's stops slotted in and what that does to the others, here and on the map.
 *
 * @arg order
 * @arg manifest the one it is on now, or null
 * @arg controller the details controller, for the map
 * @arg onAdded called with the server's answer
 * @arg onClose
 */
export default class OrderDetailsManifestFlyoutComponent extends Component {
    @service fetch;
    @service mapManager;
    @service routeEngine;
    @service notifications;
    @tracked date = firstDay(this.args.order);
    @tracked isPickingDay = false;
    @tracked rows = null;
    @tracked chosenId = null;
    @tracked fit = null;
    @tracked position = null;
    @tracked driver = null;
    @tracked vehicle = null;
    @tracked startsAt = '';

    #layer = new ManifestLayer(this.mapManager, this.routeEngine);

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.#leaveMap();
    }

    get today() {
        return dayFrom(0);
    }

    get days() {
        const [today, tomorrow] = [dayFrom(0), dayFrom(1)];
        const isOther = this.isPickingDay || ![today, tomorrow].includes(this.date);
        return [
            { key: today, label: 'Today', isOn: !isOther && this.date === today },
            { key: tomorrow, label: 'Tomorrow', isOn: !isOther && this.date === tomorrow },
            { key: 'other', label: isOther && !this.isPickingDay ? dayWord(this.date) : 'Pick a day', isOn: isOther },
        ];
    }

    get shown() {
        return (this.rows ?? []).map((row) => ({ ...row, initials: initials(row.driver), isChosen: row.id === this.chosenId, isCurrent: row.id === this.args.manifest?.id }));
    }

    get isLoaded() {
        return this.rows !== null;
    }

    get chosen() {
        return this.shown.find(({ isChosen }) => isChosen) ?? null;
    }

    get isNew() {
        return this.chosenId === NEW;
    }

    @cached
    get view() {
        return this.fit && this.fit.manifest.id === this.chosenId ? fitView(this.fit, this.position) : null;
    }

    /** What is dragged: the stops of the round, and this order's as one. */
    @cached
    get items() {
        const { view } = this;
        return view ? A([...view.before, { isBlock: true, rows: view.own }, ...view.after]) : A([]);
    }

    get canMove() {
        return this.fit?.runs.filter(({ allowed }) => allowed).length > 1;
    }

    get lastPosition() {
        return (this.fit?.stops.length ?? 0) > 0 ? this.fit.stops.length : null;
    }

    get addLabel() {
        if (this.isNew) {
            return 'Create and add';
        }
        const { view } = this;
        return view ? `${this.chosen?.isCurrent ? 'Move to' : 'Add as'} ${stopWords(view.numbers)}` : 'Add';
    }

    get canAdd() {
        return this.isNew ? Boolean(this.driver && this.date) : Boolean(this.view);
    }

    /** Who hears of it. */
    get toldLine() {
        if (this.isNew || this.chosen?.isDraft) {
            return 'A draft, nobody is told';
        }
        return this.chosen ? `${this.chosen.driver.split(' ')[0]} is told right away` : null;
    }

    @action chooseDay(key) {
        if (key === 'other') {
            this.isPickingDay = true;
            return;
        }
        this.isPickingDay = false;
        this.#setDate(key);
    }

    @action writeDay({ target }) {
        if (target.value && target.value >= this.today) {
            this.isPickingDay = false;
            this.#setDate(target.value);
        }
    }

    #setDate(date) {
        if (date !== this.date) {
            this.date = date;
            this.rows = null;
            this.#choose(null);
            this.load.perform();
        }
    }

    @action choose(id) {
        if (id !== this.chosenId) {
            this.#choose(id);
        }
    }

    #choose(id) {
        this.chosenId = id;
        this.fit = null;
        if (id && id !== NEW) {
            this.loadFit.perform(id);
        } else {
            this.loadFit.cancelAll();
            this.#leaveMap();
        }
    }

    @action sort({ targetIndex }) {
        this.moveTo(targetIndex);
    }

    @action moveTo(position) {
        this.position = allowedPosition(this.fit, position);
        this.#draw();
    }

    @action write(field, value) {
        this[field] = value?.target ? value.target.value : value;
    }

    @action async chooseDriver(driver) {
        this.driver = driver;
        const vehicle = await driver?.vehicle;
        if (!this.isDestroying && this.driver === driver) {
            this.vehicle = vehicle ?? null;
        }
    }

    #draw() {
        const { controller } = this.args;
        if (!controller?.borrowMap?.()) {
            return;
        }
        this.#layer.draw(this.view, this.fit.origin);
    }

    #leaveMap() {
        this.#layer.clear();
        this.args.controller?.returnMap?.();
    }

    /** Minimized and back, or the sheet moved. */
    @action mapChanged() {
        if (this.view) {
            this.#draw();
        }
    }

    @task({ restartable: true }) *load() {
        try {
            const { candidates } = yield this.fetch.get('fleet-ops/manifests/best-fit', { order: this.args.order.public_id, scheduled_date: this.date });
            this.rows = candidates.map(candidateRow);
        } catch (error) {
            this.rows = [];
            this.notifications.serverError(error);
        }
        this.#choose(this.rows[0]?.id ?? NEW);
    }

    @task({ restartable: true }) *loadFit(id) {
        try {
            const fit = yield this.fetch.get(`orders/${this.args.order.id}/manifest-fit/${id}`);
            this.fit = fit;
            this.position = fit.position;
            this.#draw();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *add() {
        const { chosenId, date, driver, isNew, position, startsAt, vehicle } = this;
        try {
            const answer = yield this.fetch.post(
                `orders/${this.args.order.id}/manifest`,
                isNew ? { driver: driver.id, vehicle: vehicle?.id, date, starts_at: startsAt || undefined } : { manifest: chosenId, position }
            );
            this.args.onAdded(answer);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
