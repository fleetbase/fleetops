import initialsOf from './initials-of';

const CHOSEN = '#15803d';
const FREE = '#2563eb';
const QUIET = '#64748b';
/** Past these, the list has them and the map would only fill up. */
const MOST = 8;
/** The ones the map makes room for, beside the one chosen, unless they are further away than this. */
const FRAMED = 3;
const FAR_METRES = 60000;

/** Who could take an order, on the live map: a pin each and a dotted line to the first stop. */
export default class CandidateLayer {
    #markers = new Set();
    #lines = new Set();

    constructor(mapManager, controller) {
        this.mapManager = mapManager;
        this.controller = controller;
    }

    /**
     * @param {Object[]} rows From `driverRow` or `vehicleRow`, nearest first
     * @param {String} chosenId
     * @param {Object} start Where the order starts
     * @param {Object} [options]
     * @param {String} [options.skip] One the map shows already (the order's own driver)
     * @param {Function} [options.onChoose]
     */
    draw(rows, chosenId, start, { skip = null, onChoose = null } = {}) {
        this.#wipe();
        if (!this.controller?.showsLiveBar) {
            return;
        }
        const placed = rows.filter(({ location }) => location);
        const shown = [...new Set([...placed.filter(({ id }) => id === chosenId), ...placed.slice(0, MOST)])];
        for (const row of shown) {
            const isChosen = row.id === chosenId;
            const { latitude, longitude } = row.location;
            const tone = isChosen ? CHOSEN : row.isFree && row.canDo ? FREE : QUIET;
            if (row.id !== skip) {
                const id = `candidate:${row.id}`;
                this.#markers.add(id);
                this.mapManager.addMarker(
                    id,
                    latitude,
                    longitude,
                    this.mapManager.pinOptions({
                        waypointLabel: row.mark ?? initialsOf(row.name),
                        waypointColor: tone,
                        isOutlined: !isChosen,
                        isOn: isChosen,
                        caption: {
                            title: row.name,
                            line: [row.short, row.note]
                                .filter(Boolean)
                                .filter((word, index, all) => all.findIndex((other) => other.toLowerCase() === word.toLowerCase()) === index)
                                .join(' · '),
                        },
                        onClick: () => onChoose?.(row.id),
                    })
                );
            }
            if (start) {
                const id = `candidate-line:${row.id}`;
                this.#lines.add(id);
                this.mapManager.addPolyline(
                    id,
                    [
                        [latitude, longitude],
                        [start.latitude, start.longitude],
                    ],
                    { color: tone, weight: isChosen ? 4 : 2, opacity: isChosen ? 1 : 0.6, dashed: true }
                );
            }
        }
        this.controller.showWith(
            shown
                .filter(({ metres }) => metres !== null && metres <= FAR_METRES)
                .slice(0, FRAMED + 1)
                .map(({ location }) => [location.latitude, location.longitude])
        );
        this.controller.layoutCaptions();
    }

    clear() {
        this.#wipe();
        if (!this.controller?.isDestroying) {
            this.controller?.showWith([]);
        }
    }

    #wipe() {
        this.#markers.forEach((id) => this.mapManager.removeMarker(id));
        this.#lines.forEach((id) => this.mapManager.removeOverlay(id));
        this.#markers.clear();
        this.#lines.clear();
    }
}
