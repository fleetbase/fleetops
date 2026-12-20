import { debug } from '@ember/debug';

/** The socket events that move a driver. */
const LOCATION_EVENTS = ['driver.location_changed', 'driver.simulated_location_changed'];
const SIZE = 34;

/** The driver on a route: a disc in the route's colour with an arrow along their heading. */
export function driverArrowSvg(color, heading = 0) {
    const turn = Number.isFinite(heading) && heading !== -1 ? heading : 0;
    const c = SIZE / 2;
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${SIZE}" height="${SIZE}" viewBox="0 0 ${SIZE} ${SIZE}"><circle cx="${c}" cy="${c}" r="${c - 2}" fill="${color}" stroke="#fff" stroke-width="3"/><g transform="rotate(${turn} ${c} ${c})"><path d="M${c} 8 L${c + 7} ${c + 8} L${c} ${c + 4} L${c - 7} ${c + 8} Z" fill="#fff"/></g></svg>`;
}

/** `{ latitude, longitude }`, a GeoJSON point or `[lat, lng]` → `[lat, lng]`, or null. */
export function latLngOf(value) {
    if (!value) return null;
    let pair = null;
    if (Array.isArray(value)) pair = value;
    else if (Array.isArray(value.coordinates)) pair = [value.coordinates[1], value.coordinates[0]];
    else pair = [value.latitude ?? value.lat, value.longitude ?? value.lng];
    const [lat, lng] = pair.map(Number);
    return Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0) ? [lat, lng] : null;
}

/**
 * A route's driver on the map, live: their marker (in the route's colour, turned to their heading),
 * a dashed line to their next stop, both moved by the driver's socket channel. The live map's own
 * marker for the driver is hidden meanwhile, so they are not drawn twice.
 */
export default class RouteDriver {
    #map;
    #socket;
    #intl;
    #prefix;
    #state = null;
    #consumer = null;
    #hiddenId = null;

    /** @param {Object} options `intl` for what the driver's label says */
    constructor({ mapManager, socket, prefix, intl }) {
        this.#intl = intl;
        this.#map = mapManager;
        this.#socket = socket;
        this.#prefix = prefix;
    }

    get markerId() {
        return `${this.#prefix}:driver`;
    }

    get lineId() {
        return `${this.#prefix}:driver-next`;
    }

    /**
     * Show a route's driver. `driver`: `{ id, uuid, name, location, heading }`; `next`: the next stop,
     * `{ name, location }`. Calling it again for the same driver only moves what is drawn.
     */
    show({ driver, color, next, label }) {
        if (!driver?.id) return this.clear();
        const same = this.#state?.driverId === driver.id;
        const position = latLngOf(driver.location) ?? (same ? this.#state.position : null);
        const target = latLngOf(next?.location);
        this.#state = { ...(this.#state ?? {}), driverId: driver.id, color, position, target, next, label: label ?? driver.name, heading: driver.heading ?? this.#state?.heading };
        if (!same) {
            this.#remove();
            this.#hideLiveMarker(driver.uuid);
            this.#follow(driver.id);
        }
        this.#draw(!same);
    }

    /** Take the driver off the map and stop following them. */
    clear() {
        this.#consumer?.kill?.();
        this.#consumer = null;
        this.#remove();
        if (this.#hiddenId) {
            try {
                this.#map.setMarkerVisible?.(this.#hiddenId, true);
            } catch {
                // the live map took it off already
            }
            this.#hiddenId = null;
        }
        this.#state = null;
    }

    #hideLiveMarker(uuid) {
        if (this.#hiddenId && this.#hiddenId !== uuid) this.#map.setMarkerVisible?.(this.#hiddenId, true);
        this.#hiddenId = uuid ?? null;
        if (uuid) this.#map.setMarkerVisible?.(uuid, false);
    }

    #remove() {
        try {
            this.#map.removeMarker?.(this.markerId);
            this.#map.removeOverlay?.(this.lineId);
        } catch (error) {
            debug(`[route-driver] clear: ${error?.message ?? error}`);
        }
    }

    /** The live map's own card of the driver, which this marker stands in for; without it, their name and next stop. */
    #card() {
        const record = this.#map.livemap?.markerCards?.entries.get(this.#hiddenId)?.record;
        return record ? { record, type: 'driver' } : this.#label;
    }

    #label = () => {
        const { label, next, color } = this.#state ?? {};
        return { name: label, line: next?.name ? this.#intl?.t('live-map.card.next', { name: next.name }) : null, color, labelOnly: true };
    };

    /** Draw (fresh) or move what is drawn to the current state. */
    #draw(fresh) {
        const { position, target, color, heading } = this.#state;
        if (!position) return;
        const map = this.#map;
        const [lat, lng] = position;

        // The dashed leg to the next stop, under the driver.
        if (target) {
            if (!fresh && map.adapter?._overlays?.has?.(this.lineId)) {
                map.setPolylinePath?.(this.lineId, [position, target]);
            } else {
                map.removeOverlay?.(this.lineId);
                map.addPolyline?.(this.lineId, [position, target], {
                    color,
                    weight: 4,
                    opacity: 0.95,
                    dashed: true,
                    zIndex: 420,
                    card: this.#label,
                    leafletOptions: { lineCap: 'round' },
                });
            }
        } else {
            map.removeOverlay?.(this.lineId);
        }

        if (!fresh && map.hasMarker?.(this.markerId)) {
            map.updateMarkerPosition?.(this.markerId, lat, lng, true, 800);
            if (Number.isFinite(heading) && heading !== -1) map.setMarkerRotation?.(this.markerId, heading);
            return;
        }
        const svg = driverArrowSvg(color, 0);
        const L = typeof window !== 'undefined' ? window.L : null;
        const content = document.createElement('div');
        content.innerHTML = svg;
        content.style.cssText = `width:${SIZE}px;height:${SIZE}px;line-height:0`;
        map.addMarker?.(this.markerId, lat, lng, {
            zIndexOffset: 5000,
            content,
            iconUrl: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(driverArrowSvg(color, heading))}`,
            iconSize: [SIZE, SIZE],
            iconSvg: (degrees) => driverArrowSvg(color, degrees),
            icon: L?.divIcon ? L.divIcon({ html: svg, className: 'fleetops-route-driver-marker', iconSize: [SIZE, SIZE], iconAnchor: [SIZE / 2, SIZE / 2] }) : undefined,
            rotationAngle: Number.isFinite(heading) && heading !== -1 ? heading : 0,
            rotationOrigin: 'center center',
            card: this.#card(),
        });
        // Advanced and Leaflet markers turn their content; the classic one was drawn turned already.
        if (Number.isFinite(heading) && heading !== -1 && !map.adapter?._markers?.get?.(this.markerId)?.__iconSvg) {
            map.setMarkerRotation?.(this.markerId, heading);
        }
    }

    /** Follow the driver's channel; each position moves the marker and the dashed leg. */
    async #follow(driverId) {
        this.#consumer?.kill?.();
        this.#consumer = null;
        if (!this.#socket) return;
        try {
            const channel = this.#socket.instance().subscribe(`driver.${driverId}`);
            // A consumer of our own: the channel is shared with the live map's tracking, so it stays subscribed.
            const consumer = channel.createConsumer();
            this.#consumer = consumer;
            for await (const message of consumer) {
                if (this.#consumer !== consumer || this.#state?.driverId !== driverId) break;
                if (!LOCATION_EVENTS.includes(message?.event)) continue;
                const position = latLngOf(message.data?.location);
                if (!position) continue;
                this.#state.position = position;
                if (Number.isFinite(message.data?.heading)) this.#state.heading = message.data.heading;
                this.#draw(false);
            }
        } catch (error) {
            debug(`[route-driver] socket: ${error?.message ?? error}`);
        }
    }
}
