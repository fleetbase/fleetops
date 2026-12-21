import { MAP_OBSTACLES } from '../services/map-manager';
import layoutMarkerCaptions from './marker-captions';
import mapFit from './map-fit';
import { stopMarker } from './order-details';

const ROUTE = '#2563eb';
const DETOUR = '#b45309';
const REPLACED = '#7c8aa0';
const PICKUP = '#15803d';
const ID = 'manifest-fit';

/**
 * A driver's round on the live map with one order slotted in: the round in blue, the way round
 * for the order in amber, and dashed what the driver would have driven instead.
 */
export default class ManifestLayer {
    #drawing = 0;
    #markers = [];
    #lines = [];

    constructor(mapManager, routeEngine) {
        this.mapManager = mapManager;
        this.routeEngine = routeEngine;
    }

    /**
     * @param {Object} view from `fitView`
     * @param {Object|null} origin where the driver sets off
     */
    async draw(view, origin) {
        const drawing = ++this.#drawing;
        const at = (rows) => rows.filter(({ location }) => location).map(({ location }) => [location.latitude, location.longitude]);
        const start = origin ? [[origin.latitude, origin.longitude]] : [];
        const before = [...start, ...at(view.before)];
        const own = at(view.own);
        const after = at(view.after);
        const from = before.slice(-1);
        const to = after.slice(0, 1);
        const [head, detour, replaced, tail] = await Promise.all([this.#road(before), this.#road([...from, ...own, ...to]), this.#road([...from, ...to]), this.#road(after)]);
        if (drawing !== this.#drawing) {
            return;
        }

        this.#wipe();
        this.#line('head', head, ROUTE);
        this.#line('tail', tail, ROUTE);
        if (from.length && to.length) {
            this.#line('replaced', replaced, REPLACED, { dashed: true });
        }
        this.#line('detour', detour, DETOUR);
        view.rows.forEach((row, index) => this.#mark(row, index, view));
        this.mapManager.positionWaypoints([...before, ...own, ...after], mapFit(this.mapManager));
        this.mapManager.on('moveend', this.layout);
        this.layout();
    }

    clear() {
        this.#drawing++;
        this.mapManager.off('moveend', this.layout);
        this.#wipe();
    }

    layout = () => {
        requestAnimationFrame(() => {
            if (this.#markers.length) {
                layoutMarkerCaptions(MAP_OBSTACLES);
            }
        });
    };

    async #road(points) {
        if (points.length < 2) {
            return [];
        }
        try {
            const { coordinates } = await this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), points);
            return coordinates?.length ? coordinates : points;
        } catch {
            return points;
        }
    }

    #line(name, points, color, { dashed = false } = {}) {
        if (points.length < 2) {
            return;
        }
        const id = `${ID}:${name}`;
        if (!dashed) {
            this.#lines.push(`${id}:edge`);
            this.mapManager.addPolyline(`${id}:edge`, points, { color: '#ffffff', weight: 9 });
        }
        this.#lines.push(id);
        this.mapManager.addPolyline(id, points, { color, weight: dashed ? 4 : 5, dashed });
    }

    #mark(row, index, view) {
        if (!row.location) {
            return;
        }
        const id = `${ID}:${index}`;
        // Only the first stop, this order's and the late ones say more than their number.
        const speaks = index === 0 || row.isOwn || row.mark === 'late';
        const caption = row.isOwn
            ? { title: row.name, line: row.time, note: view.own[0] === row ? view.detour : null, tone: 'warn' }
            : { title: row.name, line: row.time, note: row.mark === 'late' ? row.lateLine : null, tone: 'critical' };
        this.#markers.push(id);
        this.mapManager.addMarker(id, row.location.latitude, row.location.longitude, {
            ...this.mapManager.pinOptions({
                ...stopMarker({ ...row, mark: row.mark === 'late' ? 'late' : 'next' }),
                ...(row.mark === 'pickup' ? { waypointColor: PICKUP } : {}),
                isOn: row.isOwn,
                title: row.name,
                caption: speaks ? caption : null,
            }),
            zIndexOffset: (row.isOwn ? 2400 : 2200) - index,
        });
    }

    #wipe() {
        this.#markers.forEach((id) => this.mapManager.removeMarker(id));
        this.#lines.forEach((id) => this.mapManager.removeOverlay(id));
        this.#markers = [];
        this.#lines = [];
    }
}
