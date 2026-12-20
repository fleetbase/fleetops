import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { compassPoint, elapsed, readingOf, speedLabel } from '../../../utils/live-readings';

/** What reports where it is. */
const MOVERS = ['driver', 'vehicle', 'trailer'];

/**
 * `Map::MarkerCard::Live`: the full card of a driver's, vehicle's, place's, zone's or service area's
 * marker. What it is
 * doing right now, who and what belongs to it, then Open, Call, Center and the same items as a
 * right-click on the marker. Everything it shows comes from what the map already loaded, and
 * its numbers change as positions come in.
 *
 * @arg entry   `{ id, type, record }`
 * @arg cards   The map's MarkerCards
 * @arg menuFor `(entry) => items`
 */
export default class MapMarkerCardLiveComponent extends Component {
    @service intl;
    @service store;
    @service socket;
    @service abilities;
    @service notifications;
    @service resourceRegistry;

    @tracked now = Date.now();
    /** Null until the connection was seen open: a console that never had one has lost nothing. */
    @tracked connected = null;
    #clock = null;

    willDestroy() {
        super.willDestroy(...arguments);
        clearInterval(this.#clock);
    }

    @action startClock() {
        this.#clock = setInterval(this.tick, 1000);
        this.tick();
    }

    @action tick() {
        this.now = Date.now();
        const isOpen = this.socket.isOpen?.() ?? true;
        if (isOpen || this.connected !== null) {
            this.connected = isOpen;
        }
    }

    get record() {
        return this.args.entry.record;
    }

    get isPlace() {
        return this.args.entry.type === 'place';
    }

    get isMover() {
        return MOVERS.includes(this.args.entry.type);
    }

    get isDriver() {
        return this.args.entry.type === 'driver';
    }

    get reading() {
        return readingOf(this.record);
    }

    /** A place's phone and vendor are not in what the map loads. */
    get hydrate() {
        return this.isPlace;
    }

    get notice() {
        return this.isMover && this.record.online && this.connected === false ? this.intl.t('live-map.card.reconnecting') : null;
    }

    #ago(time) {
        const since = elapsed(time, this.now);
        return since && this.intl.t(`live-map.card.ago-${since.key}`, { count: since.count });
    }

    /** Speed, heading (or for how long it has stood still) and age. Nothing while offline: the numbers would be old. */
    get live() {
        const { reading } = this;
        if (!this.isMover || !this.record.online || (reading.speed === null && reading.at === null)) {
            return null;
        }

        const since = reading.isStopped ? elapsed(reading.stoppedAt, this.now) : null;
        const readings = [
            { label: this.intl.t('live-map.card.speed'), value: speedLabel(reading.speed) },
            since
                ? { label: this.intl.t('live-map.card.stopped'), value: this.intl.t(`live-map.card.for-${since.key}`, { count: since.count }) }
                : { label: this.intl.t('live-map.card.heading'), value: compassPoint(reading.heading) },
            { label: this.intl.t('live-map.card.updated'), value: this.#ago(reading.at) },
        ].filter(({ value }) => value);

        return readings.length ? readings : null;
    }

    get facts() {
        const { record } = this;
        if (!this.isMover) {
            return null;
        }

        const t = (key) => this.intl.t(`live-map.card.${key}`);
        const { order } = this.reading;
        const facts = [];

        if (!record.online) {
            facts.push({ label: t('last-seen'), value: this.#ago(this.reading.at) });
        }
        if (this.isDriver) {
            const vehicle = record.vehicle_uuid ? this.store.peekRecord('vehicle', record.vehicle_uuid) : null;
            facts.push({ label: t('vehicle'), related: vehicle, relatedType: 'vehicle', value: record.vehicle_name });
        } else {
            const driver = [...this.args.cards.entries.values()].find((entry) => entry.type === 'driver' && entry.record.vehicle_uuid === record.id)?.record;
            facts.push({ label: t('driver'), related: driver, relatedType: 'driver', value: record.driver_name });
        }
        if (order) {
            const canOpen = order.id && this.abilities.can('fleet-ops view order');
            facts.push({ label: t('order'), value: order.reference, open: canOpen ? () => this.openOrder(order) : null });
        }
        if (this.isDriver) {
            facts.push({ label: t('phone'), value: record.phone });
        } else {
            const trailer = record.trailers?.[0];
            if (trailer) {
                facts.push({ label: t('trailer'), related: trailer, relatedType: 'trailer', value: trailer.displayName ?? trailer.name });
            }
            facts.push({ label: t('model'), value: [record.year, record.make, record.model].filter(Boolean).join(' ') });
        }

        return facts;
    }

    async openOrder({ id }) {
        try {
            const order = await this.store.findRecord('order', id);
            await this.resourceRegistry.open(order, { resourceType: 'order' });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    get canView() {
        return Boolean(this.args.cards.onOpen) && this.abilities.can(`fleet-ops view ${this.args.entry.type}`);
    }

    get quickActions() {
        const { record } = this;
        const { entry, cards } = this.args;

        return [
            this.isDriver && record.phone ? { key: 'call', label: this.intl.t('live-map.card.call'), icon: 'phone', href: `tel:${record.phone.replace(/[^+\d]/g, '')}` } : null,
            cards.onCenter ? { key: 'center', label: this.intl.t('live-map.card.center'), icon: 'crosshairs', fn: () => cards.onCenter(entry), keepOpen: true } : null,
        ];
    }

    get menu() {
        return this.args.menuFor?.(this.args.entry) ?? [];
    }

    @action onView() {
        this.args.cards.onOpen(this.args.entry);
    }
}
