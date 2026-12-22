import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import Point from '@fleetbase/fleetops-data/utils/geojson/point';
import addressAt, { ADDRESS_KEYS } from '../../../utils/address-at';
import { pointOf } from '../../../utils/map-in-view';
import { kmBetween } from '../../../utils/route-plan';

const PIN = 'new-order-new-place';
const PIN_COLOR = '#2563eb';
const ZOOM = 17;

/**
 * A new place: its address, and its pin on the live map. The pin is put by the address, by a
 * click on the map or by dragging it, and the address follows it.
 * `@place`, `@isMore`, `@moreLine`, `@onToggleMore`.
 */
export default class OrderFormCreatePlaceComponent extends Component {
    @service fetch;
    @service mapManager;
    @service location;
    @tracked movedLine = null;
    @tracked isLooking = false;
    @tracked address = this.args.place.street1 ?? '';
    #request = 0;

    @action setup() {
        this.mapManager.on('click', this.onMapClick);
        document.documentElement.classList.add('fleetops-is-picking');
        this.showPin(true);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.#request++;
        this.mapManager.off('click', this.onMapClick);
        this.mapManager.removeMarker(PIN);
        document.documentElement.classList.remove('fleetops-is-picking');
    }

    get hasPin() {
        return Boolean(this.args.place.hasValidCoordinates);
    }

    get line() {
        if (this.isLooking) {
            return 'Looking up the address…';
        }
        return this.movedLine ?? (this.hasPin ? 'Drag the pin to the right door. The address follows.' : 'Search the address, or click the map to put the pin.');
    }

    onMapClick = ({ latlng } = {}) => {
        if (Number.isFinite(latlng?.lat) && Number.isFinite(latlng?.lng)) {
            this.moveTo({ lat: latlng.lat, lng: latlng.lng });
        }
    };

    showPin(isCentred) {
        const at = this.hasPin ? pointOf(this.args.place) : null;
        this.mapManager.removeMarker(PIN);
        if (!at) {
            return;
        }
        this.mapManager.addMarker(PIN, at.lat, at.lng, {
            ...this.mapManager.pinOptions({ waypointLabel: '+', waypointColor: PIN_COLOR, isOn: true, title: 'The new place' }),
            zIndexOffset: 3000,
            draggable: true,
            onDragEnd: (to) => this.moveTo(to),
        });
        // In the part of the map no window covers, where there is one.
        if (isCentred && !this.mapManager.showInView(this.args.place, { zoom: ZOOM })) {
            this.mapManager.flyTo(at.lat, at.lng, ZOOM);
        }
    }

    @action setStreet(text) {
        this.address = text;
        this.args.place.set('street1', text);
    }

    /** One of the addresses found for what was typed. */
    @action chooseAddress(found) {
        const { place } = this.args;
        const kept = place.name;
        ADDRESS_KEYS.filter((key) => key !== 'name').forEach((key) => place.set(key, found[key] ?? null));
        place.set('name', kept || found.name || null);
        place.set('location', found.location ?? null);
        this.address = place.street1 ?? '';
        this.movedLine = null;
        this.showPin(true);
    }

    async moveTo(to) {
        const { place } = this.args;
        const from = this.hasPin ? pointOf(place) : null;
        const request = ++this.#request;
        place.set('location', new Point(to.lng, to.lat));
        this.showPin(false);
        this.isLooking = true;
        const found = await addressAt(this.fetch, to);
        if (request !== this.#request) {
            return;
        }
        this.isLooking = false;
        ADDRESS_KEYS.filter((key) => key !== 'name' && found[key]).forEach((key) => place.set(key, found[key]));
        this.address = place.street1 ?? '';
        const metres = from ? Math.round(kmBetween([from.lat, from.lng], [to.lat, to.lng]) * 1000) : null;
        const looked = found.street1 || found.address ? 'The address was looked up again.' : 'No address was found there, so the one here is kept.';
        this.movedLine = metres === null ? null : `Pin moved ${metres.toLocaleString()} m. ${looked}`;
    }

    @action coordinatesChanged() {
        this.movedLine = null;
        this.showPin(true);
    }

    get coordinates() {
        const at = this.hasPin ? pointOf(this.args.place) : null;
        return at ? `${at.lat.toFixed(6)}, ${at.lng.toFixed(6)}` : '';
    }

    /** "1.2709, 103.8098", as copied from any map. Anything else is put back. */
    @action setCoordinates({ target }) {
        const [lat, lng] = target.value.split(',').map((part) => (part.trim() ? Number(part) : NaN));
        if (Math.abs(lat) <= 90 && Math.abs(lng) <= 180) {
            this.args.place.set('location', new Point(lng, lat));
            this.coordinatesChanged();
        } else {
            target.value = this.coordinates;
        }
    }
}
