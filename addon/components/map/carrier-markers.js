import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { task, rawTimeout } from 'ember-concurrency';
import { bookingStatus } from '../../utils/carrier-format';

const REFRESH_MS = 20000;
const FALLBACK_ICON = '/engines-dist/images/map-marker.png';

/**
 * M1 · The drivers that carriers sent, on the live map: one marker for each open booking whose carrier says
 * where its driver is, with the carrier's name beside it so that it is not taken for one of your own.
 * It draws nothing itself; the markers are the map's. Nothing is asked while no carrier account is on.
 */
export default class MapCarrierMarkersComponent extends Component {
    @service mapManager;
    @service carrierDispatch;

    #shown = new Set();

    constructor() {
        super(...arguments);
        this.follow.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.clear();
    }

    clear() {
        for (const id of this.#shown) {
            this.mapManager.setMarkerCaption(id, null);
            this.mapManager.removeMarker(id);
        }
        this.#shown.clear();
    }

    @task *follow() {
        yield this.carrierDispatch.loadUsable();
        while (true) {
            if (this.carrierDispatch.usable && this.mapManager.isReady && !document.hidden) {
                try {
                    const { positions } = yield this.carrierDispatch.positions();
                    yield this.draw(positions ?? []);
                } catch {
                    // the map goes on without them; the next round asks again
                }
            }
            // rawTimeout: a plain timer, so a test's settled() does not wait on the next refresh
            yield rawTimeout(REFRESH_MS);
        }
    }

    async draw(bookings) {
        const seen = new Set();
        for (const booking of bookings) {
            const { lat, lng, heading } = booking.position ?? {};
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                continue;
            }
            const id = `carrier-booking-${booking.id}`;
            seen.add(id);
            if (this.mapManager.hasMarker(id)) {
                this.mapManager.updateMarkerPosition(id, lat, lng, true, 500);
            } else {
                await this.mapManager.addMarker(id, lat, lng, {
                    iconUrl: booking.logo ?? FALLBACK_ICON,
                    iconSize: [24, 24],
                    alt: `${booking.carrier_name} driver`,
                    title: `${booking.carrier_name} · ${booking.order ?? ''}`,
                    tag: 'carrier',
                });
                this.#shown.add(id);
            }
            if (Number.isFinite(heading)) {
                this.mapManager.setMarkerRotation(id, heading);
            }
            this.mapManager.setMarkerCaption(id, {
                title: booking.carrier_name,
                line: [booking.order, booking.driver?.name].filter(Boolean).join(' · '),
                note: bookingStatus(booking.status, booking).label,
                tone: 'info',
            });
        }
        for (const id of [...this.#shown]) {
            if (!seen.has(id)) {
                this.mapManager.setMarkerCaption(id, null);
                this.mapManager.removeMarker(id);
                this.#shown.delete(id);
            }
        }
    }
}
