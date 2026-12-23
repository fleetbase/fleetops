import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { LIVE_MAP_BACKDROP, MANAGED_LIVE_MAP_LAYERS, requestedLayerFilter, requestedLayerIds } from '../../utils/canvas-shell';

/**
 * `Map::BackdropLiveMap` — the live map as the canvas backdrop.
 *
 * Rendered by the engine's application template (portalled into the element
 * `Map::LiveMapBackdrop` provides), so it stays mounted across Fleet-Ops routes.
 * It wraps `Map::LeafletLiveMap`, which picks Leaflet or Google Maps (and the
 * configured tile provider) from the map settings, exactly as the classic map
 * view does.
 *
 * It renders the backdrop service's `state`:
 * - `layers`: the categories (drivers, vehicles, places) routes asked for are
 *   shown and the other managed ones hidden; with no requests, drivers and vehicles.
 * - `fitBounds`: `[[south, west], [north, east]]` (or a provider bounds object).
 * - `focus`: `{ latitude, longitude, zoom? }`.
 *
 * Routes never touch the map object: they `request()` and `release()` layers.
 */
export default class MapBackdropLiveMapComponent extends Component {
    @service canvasShell;
    @service mapManager;
    @service leafletMapManager;
    @service leafletLayerVisibilityManager;

    livemap = null;
    map = null;
    #lastFitBounds = null;
    #lastFocus = null;

    get backdrop() {
        return this.args.backdrop ?? this.canvasShell.backdrop;
    }

    get state() {
        return this.backdrop?.state ?? null;
    }

    /** Which drivers, vehicles and places the map shows; see `requestedLayerFilter`. */
    get layerFilter() {
        return requestedLayerFilter(this.state);
    }

    get isLeaflet() {
        return this.map !== null && typeof this.map?.getPane === 'function';
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.backdrop?.setInstance?.(null, LIVE_MAP_BACKDROP);
        this.map = null;
        this.livemap = null;
    }

    @action didLoad(event) {
        const map = event?.target ?? null;
        this.map = map;
        this.livemap = map?.livemap ?? this.mapManager._livemap ?? null;
        this.backdrop?.setInstance?.(map, LIVE_MAP_BACKDROP);
        this.applyState();
    }

    /**
     * Apply the backdrop state to the map. Runs on load and whenever the state changes.
     */
    @action applyState() {
        if (!this.map) {
            return;
        }

        this.reclaim();
        this.applyLayers();
        this.applyView();
    }

    /**
     * Another Fleet-Ops route may have mounted its own map since (an order form,
     * a driver's location card), leaving the map services pointing at it. Point
     * them back at the backdrop map before applying a request.
     */
    reclaim() {
        if (!this.isLeaflet || this.leafletMapManager.map === this.map) {
            return;
        }

        this.leafletMapManager.setMap?.(this.map);
        if (this.livemap) {
            this.mapManager.setLivemap?.(this.livemap);
        }
        this.mapManager.setActiveProvider?.('leaflet');
        this.mapManager.setMapInstance?.(this.map);
    }

    applyLayers() {
        if (!this.isLeaflet) {
            return;
        }

        const visible = new Set(requestedLayerIds(this.state));
        for (const category of MANAGED_LIVE_MAP_LAYERS) {
            if (visible.has(category)) {
                this.leafletLayerVisibilityManager.showCategory(category);
            } else {
                this.leafletLayerVisibilityManager.hideCategory(category);
            }
        }
    }

    applyView() {
        const { fitBounds = null, focus = null } = this.state ?? {};

        if (fitBounds && fitBounds !== this.#lastFitBounds) {
            this.#lastFitBounds = fitBounds;
            this.mapManager.fitBounds?.(fitBounds, { padding: [48, 48] });
        } else if (!fitBounds) {
            this.#lastFitBounds = null;
        }

        if (focus && focus !== this.#lastFocus) {
            this.#lastFocus = focus;
            const { latitude, longitude, zoom } = focus;
            if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
                this.mapManager.flyTo?.(latitude, longitude, zoom ?? this.mapManager.getZoom?.() ?? 14);
            }
        } else if (!focus) {
            this.#lastFocus = null;
        }
    }
}
