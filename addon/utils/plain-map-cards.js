import MarkerCards from './marker-cards';
import { markerBoxAt } from './marker-card-placement';

const pair = (value) => (value ? (Array.isArray(value) ? value : [value.x ?? value, value.y ?? value]) : undefined);

/** The box of a Leaflet layer that marks a point: a marker's icon, or a circle marker. Null off the map. */
export function leafletLayerBox(layer) {
    if (!layer?._map || typeof layer.getLatLng !== 'function') {
        return null;
    }

    const point = layer._map.latLngToContainerPoint(layer.getLatLng());
    if (typeof layer.getRadius === 'function') {
        const size = 2 * layer.getRadius();
        return markerBoxAt(point, [size, size]);
    }

    const element = layer.getElement?.();
    const { iconSize, iconAnchor } = layer.options?.icon?.options ?? {};
    // An icon with no size of its own is as large as what it holds.
    const size = pair(iconSize) ?? (element ? [element.offsetWidth, element.offsetHeight] : undefined);
    return markerBoxAt(point, size, pair(iconAnchor) ?? null);
}

/**
 * The labels and cards of a Leaflet map that is not the live map: a tab's, a widget's, a dialog's.
 * Such a map binds each marker, area or line as it is added, and draws them with
 * `<Map::MarkerCards @cards={{this.cards}} @plain={{true}} />` over itself:
 *
 *     cards = new PlainMapCards();
 *     <layers.marker @onAdd={{fn this.cards.layerAdded (hash id="…" type="place" record=@place)}} />
 *
 * An entry is `{ id, type, record }` or `{ id, card }`; see utils/marker-cards.
 */
export default class PlainMapCards extends MarkerCards {
    #layers = new Map();
    #map = null;

    /** @param {Object} [options] As MarkerCards takes them, but the map need not be told */
    constructor(options = {}) {
        super({
            boxOf: (id) => leafletLayerBox(this.#layers.get(id)),
            boxAt: (at) => (this.#map ? markerBoxAt(this.#map.latLngToContainerPoint(at), [0, 0]) : null),
            onCenter: ({ id }) => this.#center(id),
            ...options,
        });
    }

    /** For `@onAdd`. */
    layerAdded = (entry, { target }) => {
        this.bind(target, entry);
    };

    bind(layer, { id, type, record, card }) {
        // Markers stand on the map; a layer added to a group has its map too by now.
        const map = layer._map;
        if (map && map !== this.#map) {
            this.#map?.off?.('click', this.mapClicked);
            this.#map = map;
            map.on('click', this.mapClicked);
        }

        if (card) {
            this.addCard(id, card);
        } else {
            this.entries.set(id, { id, type, record });
        }

        const isNew = this.#layers.get(id) !== layer;
        this.#layers.set(id, layer);
        if (!isNew) {
            return;
        }

        const isPoint = typeof layer.getLatLng === 'function' && typeof layer.getBounds !== 'function';
        const at = ({ latlng }) => (isPoint ? null : latlng);
        layer.on('mouseover', (event) => this.enter(id, at(event)));
        if (!isPoint) {
            layer.on('mousemove', (event) => this.moveTo(id, at(event)));
        }
        layer.on('mouseout', () => this.leave(id));
        layer.on('click', (event) => this.click(id, at(event), event.originalEvent));
        layer.on('remove', () => {
            if (this.#layers.get(id) === layer) {
                this.#layers.delete(id);
                this.remove(id);
            }
        });
    }

    #center(id) {
        const layer = this.#layers.get(id);
        if (layer?.getLatLng) {
            this.#map?.panTo(layer.getLatLng());
        }
    }

    dispose() {
        this.#map?.off?.('click', this.mapClicked);
        this.#map = null;
        this.#layers.clear();
        super.dispose();
    }
}
