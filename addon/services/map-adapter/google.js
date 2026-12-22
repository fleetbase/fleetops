/* global google */
/**
 * GoogleMapsAdapter
 *
 * Implements the MapAdapterInterface using the Google Maps JavaScript API.
 * Provides 1-to-1 feature parity with the LeafletAdapter, including:
 *
 *   - Live tracking markers with smooth animation (custom rAF interpolation)
 *   - Marker rotation via CSS transforms on AdvancedMarkerElement
 *   - Geofence drawing via GoogleMapsDrawTool (Google removed the DrawingManager in 3.65)
 *   - Editable polygons and circles
 *   - Custom right-click context menus
 *   - GeoJSON rendering via the Data layer
 *   - Custom tile overlays via ImageMapType
 *   - Normalized event system matching the Leaflet adapter's event names
 *
 * Prerequisites:
 *   - `GOOGLE_MAPS_API_KEY` must be set in config/environment.js
 *   - `GOOGLE_MAPS_MAP_ID` must be set for AdvancedMarkerElement support
 *   - The Google Maps JS API is loaded lazily on first initializeMap() call
 *
 * @module services/map-adapter/google
 */
import MapAdapterInterface from '../map-adapter-interface';
import { getOwner } from '@ember/application';
import { isArray } from '@ember/array';
import { debug } from '@ember/debug';
import { captionAdded } from '../../utils/marker-captions';
import { waypointCaptionHtml, waypointIconHtml } from '../../utils/route-colors';
import escapeHtml from '../../utils/escape-html';
import { markerBoxAt } from '../../utils/marker-card-placement';
import GoogleMapsDrawTool from '../../utils/google-maps-draw-tool';
import { Circle, Feature, Polygon } from '@fleetbase/fleetops-data/utils/geojson';
import googleDarkMapStyles, { isThemedMapType } from '../../utils/google-map-theme-styles';

const DEFAULT_GOOGLE_MAP_STYLES = [
    {
        featureType: 'all',
        elementType: 'labels.icon',
        stylers: [{ visibility: 'off' }],
    },
    {
        featureType: 'poi',
        elementType: 'all',
        stylers: [{ visibility: 'off' }],
    },
    {
        featureType: 'transit',
        elementType: 'all',
        stylers: [{ visibility: 'off' }],
    },
    {
        featureType: 'administrative.land_parcel',
        elementType: 'all',
        stylers: [{ visibility: 'off' }],
    },
    {
        featureType: 'road',
        elementType: 'labels.icon',
        stylers: [{ visibility: 'off' }],
    },
    {
        featureType: 'landscape.man_made',
        elementType: 'labels',
        stylers: [{ visibility: 'off' }],
    },
];

export function buildGoogleMapStyles({ showTransitLayer = false, googleOptions = {}, theme = 'light', mapTypeId = 'roadmap' } = {}) {
    const transitStyles = showTransitLayer ? DEFAULT_GOOGLE_MAP_STYLES.filter((style) => style.featureType !== 'transit') : DEFAULT_GOOGLE_MAP_STYLES;
    const baseStyles = theme === 'dark' && isThemedMapType(mapTypeId) ? [...googleDarkMapStyles(), ...transitStyles] : transitStyles;

    if (googleOptions.styles === undefined) {
        return baseStyles;
    }

    return [...baseStyles, ...googleOptions.styles];
}

function buildWaypointMarkerContent(label, color, options = {}) {
    const wrapper = document.createElement('div');
    wrapper.className = 'fleetops-map-marker';
    wrapper.style.cssText = 'transform-origin: center center; display: block;';
    wrapper.innerHTML = waypointIconHtml(label, color, options);
    return wrapper;
}

function buildWaypointMarkerSvg(label, color, { isOutlined = false } = {}) {
    const [fill, ink] = isOutlined ? ['white', color] : [color, 'white'];
    const svg = `
        <svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" viewBox="0 0 34 34">
            <circle cx="17" cy="17" r="15" fill="${fill}" stroke="${ink}" stroke-width="${isOutlined ? 3 : 2}" />
            <text x="17" y="21" text-anchor="middle" font-family="Inter, Arial, sans-serif" font-size="14" font-weight="700" fill="${ink}">${escapeHtml(label)}</text>
        </svg>
    `;

    return `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`;
}

/**
 * Leaflet-style fit padding as Google's `{ top, right, bottom, left }`: `padding`
 * ([x, y]) on every side, then `paddingTopLeft` and `paddingBottomRight` ([x, y])
 * for their sides, so a fit can keep clear of a window over one side of the map.
 *
 * @param {Object} options
 * @returns {Object|null}
 */
export function googlePadding(options = {}) {
    const { padding, paddingTopLeft, paddingBottomRight } = options;
    if (!padding && !paddingTopLeft && !paddingBottomRight) return null;
    const [x = 0, y = 0] = Array.isArray(padding) ? padding : [];
    const result = { top: y, right: x, bottom: y, left: x };
    if (Array.isArray(paddingTopLeft)) {
        result.left = paddingTopLeft[0] ?? result.left;
        result.top = paddingTopLeft[1] ?? result.top;
    }
    if (Array.isArray(paddingBottomRight)) {
        result.right = paddingBottomRight[0] ?? result.right;
        result.bottom = paddingBottomRight[1] ?? result.bottom;
    }
    return result;
}

export default class GoogleMapsAdapter extends MapAdapterInterface {
    // ─── Internal State ────────────────────────────────────────────────────────

    /** @type {google.maps.Map|null} */
    _map = null;

    /** @type {Map<string, google.maps.marker.AdvancedMarkerElement>} */
    _markers = new Map();

    /** @type {Map<string, google.maps.Polygon|google.maps.Polyline|google.maps.Circle>} */
    _overlays = new Map();

    /** @type {Map<string, google.maps.Data>} */
    _geojsonLayers = new Map();

    /** @type {GoogleMapsDrawTool|null} */
    _drawTool = null;

    /** @type {HTMLElement|null} DOM element for the custom draw toolbar */
    _drawControlEl = null;

    /** The draw and edit bars carry the caller's prompt (`hint`), so callers need no toast. */
    supportsDrawHints = true;

    /** @type {google.maps.ImageMapType|null} */
    _customTileLayer = null;

    /** @type {google.maps.TrafficLayer|null} */
    _trafficLayer = null;

    /** @type {google.maps.TransitLayer|null} */
    _transitLayer = null;

    /** @type {Map<string, Function[]>} Normalized event name → array of [handler, gmListener] pairs */
    _eventListeners = new Map();

    /** @type {Map<string, HTMLElement>} Context menu DOM elements */
    _contextMenuEls = new Map();

    /** @type {Map<string, Array>} */
    _contextMenus = new Map();

    /** @type {Map<string, Function>} Active animation frame cancel functions */
    _animations = new Map();

    /** Markers asked for whose library is still loading, by id. */
    #pendingMarkers = new Map();

    /** @type {boolean} Whether the Google Maps API has been loaded */
    _apiLoaded = false;

    /** @type {*|null} */
    _advancedMarkerElementClass = null;

    /** @type {boolean} */
    _supportsAdvancedMarkers = false;

    /** The map theme drawn now: 'light' or 'dark'. */
    _theme = 'light';

    /** The Map ID the map was made with, if any: its theme is fixed at creation. */
    _mapId = null;

    /** The view settings the styles were last built from. */
    _styleOptions = {};

    /** @type {Object|null} */
    _drawControlConfig = null;

    /** @type {HTMLElement|null} */
    _drawActionEl = null;

    /** @type {*|null} */
    _selectedOverlay = null;

    /** @type {Set<*>} */
    _draftOverlays = new Set();

    /** @type {Set<*>} */
    _pendingDeletedDrafts = new Set();

    /** @type {Function|null} */
    _contextMenuCleanup = null;

    /** @type {google.maps.OverlayView|null} */
    _projectionOverlay = null;

    // ─── Lifecycle ─────────────────────────────────────────────────────────────

    async initializeMap(element, options = {}) {
        this.destroyMap();
        await this.#loadGoogleMapsApi(options);
        const googleMaps = window.google;
        const { Map } = await googleMaps.maps.importLibrary('maps');
        const { AdvancedMarkerElement } = await googleMaps.maps.importLibrary('marker');
        this._advancedMarkerElementClass = AdvancedMarkerElement;
        const mergedGoogleOptions = options.googleOptions ?? {};
        const mapTypeId = options.mapTypeId ?? googleMaps.maps.MapTypeId.ROADMAP;
        this._theme = options.theme === 'dark' ? 'dark' : 'light';
        const mergedMapStyles = buildGoogleMapStyles({
            showTransitLayer: options.showTransitLayer,
            googleOptions: mergedGoogleOptions,
            theme: this._theme,
            mapTypeId,
        });
        const mapId = options.mapId ?? mergedGoogleOptions.mapId ?? this.#getConfig()?.googleMaps?.mapId ?? this.#getConfig()?.GOOGLE_MAPS_MAP_ID ?? null;
        this._supportsAdvancedMarkers = Boolean(mapId && mapId !== 'FLEETOPS_MAP');
        this._mapId = mapId || null;

        this._map = new Map(element, {
            center: { lat: options.lat ?? 1.3521, lng: options.lng ?? 103.8198 },
            zoom: options.zoom ?? 12,
            mapTypeId,
            disableDefaultUI: options.disableDefaultUI ?? true,
            gestureHandling: options.gestureHandling ?? 'greedy',
            clickableIcons: mergedGoogleOptions.clickableIcons ?? false,
            ...mergedGoogleOptions,
            // A Map ID map takes its light or dark look from colorScheme, which can only be set here.
            ...(mapId ? { mapId, colorScheme: this._theme === 'dark' ? 'DARK' : 'LIGHT' } : {}),
            styles: mergedMapStyles,
        });

        await this.applyViewSettings(options);
        this.#initDrawTool();

        debug('[GoogleMapsAdapter] Map initialized');
        return this._map;
    }

    destroyMap() {
        // Cancel all running animations
        for (const cancel of this._animations.values()) {
            cancel();
        }
        this._animations.clear();

        // Remove all markers
        for (const marker of this._markers.values()) {
            marker.map = null;
        }
        this._markers.clear();

        // Remove all overlays
        for (const overlay of this._overlays.values()) {
            overlay.setMap(null);
        }
        this._overlays.clear();
        this._routingControls.clear();

        // Close all popups

        // Remove context menus
        for (const el of this._contextMenuEls.values()) {
            el.remove();
        }
        this._contextMenuEls.clear();
        this._contextMenus.clear();
        this._eventListeners.clear();

        // Remove draw control
        this._drawControlEl?.remove();
        this._drawControlEl = null;
        this._drawActionEl?.remove();
        this._drawActionEl = null;
        this._drawTool?.destroy();
        this._drawTool = null;
        this._selectedOverlay = null;
        this._draftOverlays.clear();
        this._pendingDeletedDrafts.clear();
        this._contextMenuCleanup?.();
        this._contextMenuCleanup = null;
        this._projectionOverlay?.setMap?.(null);
        this._projectionOverlay = null;
        this._supportsAdvancedMarkers = false;
        this._trafficLayer?.setMap(null);
        this._trafficLayer = null;
        this._transitLayer?.setMap(null);
        this._transitLayer = null;

        this._map = null;
        debug('[GoogleMapsAdapter] Map destroyed');
    }

    /**
     * Show the map in a light or dark theme.
     *
     * Without a Map ID the JSON styles change in place. A Map ID map's colorScheme can
     * only be set when it is made, so the caller has to make it again.
     *
     * @param {String} theme 'light' or 'dark'
     * @return {String} 'unchanged', 'restyled' or 'recreate'
     */
    applyTheme(theme) {
        const next = theme === 'dark' ? 'dark' : 'light';
        if (!this._map || next === this._theme) return 'unchanged';

        this._theme = next;
        if (this._mapId) return 'recreate';

        this._map.setOptions({
            styles: buildGoogleMapStyles({ ...this._styleOptions, theme: next, mapTypeId: this._map.getMapTypeId() }),
        });
        return 'restyled';
    }

    invalidateSize() {
        if (!this._map) return;
        google.maps.event.trigger(this._map, 'resize');
    }

    async applyViewSettings(options = {}) {
        if (!this._map) return;

        const googleMaps = window.google;
        const { TrafficLayer, TransitLayer } = await googleMaps.maps.importLibrary('maps');
        const mapTypeId = options.mapTypeId ?? googleMaps.maps.MapTypeId.ROADMAP;
        const showTrafficLayer = Boolean(options.showTrafficLayer);
        const showTransitLayer = Boolean(options.showTransitLayer);
        const googleOptions = options.googleOptions ?? {};

        this._styleOptions = { showTransitLayer, googleOptions };
        this._map.setMapTypeId?.(mapTypeId);
        this._map.setOptions?.({
            styles: buildGoogleMapStyles({
                showTransitLayer,
                googleOptions,
                theme: this._theme,
                mapTypeId,
            }),
        });

        if (showTrafficLayer) {
            if (!this._trafficLayer) {
                this._trafficLayer = new TrafficLayer();
            }
            this._trafficLayer.setMap(this._map);
        } else if (this._trafficLayer) {
            this._trafficLayer.setMap(null);
            this._trafficLayer = null;
        }

        if (showTransitLayer) {
            if (!this._transitLayer) {
                this._transitLayer = new TransitLayer();
            }
            this._transitLayer.setMap(this._map);
        } else if (this._transitLayer) {
            this._transitLayer.setMap(null);
            this._transitLayer = null;
        }

        debug(`[GoogleMapsAdapter] Applied view settings: mapTypeId=${mapTypeId}, traffic=${showTrafficLayer}, transit=${showTransitLayer}`);
    }

    // ─── Viewport ──────────────────────────────────────────────────────────────

    setCenter(lat, lng, zoom) {
        if (!this._map) return;
        this._map.setCenter({ lat, lng });
        if (zoom !== undefined) this._map.setZoom(zoom);
    }

    flyTo(lat, lng, zoom, options = {}) {
        if (!this._map) return;
        // Google Maps has no built-in flyTo; use panTo + optional zoom change
        this._map.panTo({ lat, lng });
        if (zoom !== undefined) {
            // Delay zoom slightly to allow pan animation to start
            setTimeout(() => this._map?.setZoom(zoom), options.delay ?? 200);
        }
    }

    fitBounds(bounds, options = {}) {
        if (!this._map) return;
        const gmBounds = this.#normalizeBounds(bounds);
        if (!gmBounds) return;
        const maxZoom = Number.isFinite(options.maxZoom) ? options.maxZoom : null;
        const padding = googlePadding(options);
        // `fractionalZoom`: fit closely, between whole zoom levels.
        if (options.fractionalZoom) this.setFractionalZoom(true);

        if (maxZoom !== null) {
            google.maps.event.addListenerOnce(this._map, 'idle', () => {
                const currentZoom = this._map?.getZoom?.();
                if (Number.isFinite(currentZoom) && currentZoom > maxZoom) {
                    this._map?.setZoom?.(maxZoom);
                }
            });
        }

        if (padding) {
            this._map.fitBounds(gmBounds, padding);
        } else {
            this._map.fitBounds(gmBounds);
        }
    }

    panTo(lat, lng) {
        if (!this._map) return;
        this._map.panTo({ lat, lng });
    }

    /** Allow zoom levels between whole steps (true), or whole steps only again (false, rounding the current zoom). */
    setFractionalZoom(enabled) {
        if (!this._map) return;
        this._map.setOptions({ isFractionalZoomEnabled: Boolean(enabled) });
        if (!enabled) {
            const zoom = this._map.getZoom?.();
            if (Number.isFinite(zoom) && zoom !== Math.round(zoom)) this._map.setZoom(Math.round(zoom));
        }
    }

    zoomIn() {
        if (!this._map) return;
        this._map.setZoom(this._map.getZoom() + 1);
    }

    zoomOut() {
        if (!this._map) return;
        this._map.setZoom(this._map.getZoom() - 1);
    }

    getZoom() {
        return this._map?.getZoom() ?? 0;
    }

    getCenter() {
        const c = this._map?.getCenter();
        return c ? { lat: c.lat(), lng: c.lng() } : { lat: 0, lng: 0 };
    }

    getBounds() {
        const b = this._map?.getBounds();
        if (!b) {
            return [
                [0, 0],
                [0, 0],
            ];
        }

        return [
            [b.getSouthWest().lat(), b.getSouthWest().lng()],
            [b.getNorthEast().lat(), b.getNorthEast().lng()],
        ];
    }

    // ─── Markers ───────────────────────────────────────────────────────────────

    async addMarker(id, lat, lng, options = {}) {
        if (!this._map) return null;

        options = { ...options, ...this.markerHandlers(id, options) };
        if (options.card) {
            // Its label says it; the browser's own tooltip would cover that.
            options = { ...options, alt: options.alt ?? options.title, title: '' };
        }

        if (!this._supportsAdvancedMarkers) {
            const classicMarker = this.#createClassicMarker(lat, lng, options);
            if (!classicMarker) return null;

            this.registerMarker(id, classicMarker);
            return classicMarker;
        }

        // Removed, or drawn again under the same id, while the library loads: this one is no longer wanted.
        const turn = {};
        this.#pendingMarkers.set(id, turn);
        const { AdvancedMarkerElement } = await google.maps.importLibrary('marker');
        if (!this._map || this.#pendingMarkers.get(id) !== turn) return null;
        this.#pendingMarkers.delete(id);

        // Build the content element — either a custom HTML element or an img icon
        let content = options.content ?? null;
        if (!content && options.iconUrl) {
            const img = document.createElement('img');
            img.src = options.iconUrl;
            const size = options.iconSize ?? [24, 24];
            img.width = size[0];
            img.height = size[1];
            img.style.width = `${size[0]}px`;
            img.style.height = `${size[1]}px`;
            img.style.maxWidth = 'none';
            img.style.maxHeight = 'none';
            img.style.objectFit = 'contain';
            img.style.display = 'block';
            img.alt = options.alt ?? options.title ?? '';
            // Wrapper div allows rotation transforms without affecting the anchor
            const wrapper = document.createElement('div');
            wrapper.className = 'fleetops-map-marker';
            wrapper.style.cssText = `width: ${size[0]}px; height: ${size[1]}px; max-width: ${size[0]}px; max-height: ${size[1]}px; line-height: 0; transform-origin: center center; display: block; overflow: visible;`;
            wrapper.appendChild(img);
            content = wrapper;
        }

        if (content && options.title) {
            content.setAttribute?.('title', options.title);
        }

        const marker = new AdvancedMarkerElement({
            map: this._map,
            position: { lat, lng },
            content,
            title: options.title ?? '',
            zIndex: options.zIndexOffset ?? 0,
            gmpDraggable: options.draggable === true,
        });
        this.#bindDragEnd(marker, options);

        // Apply initial rotation
        if (options.rotationAngle && content) {
            content.style.transform = `rotate(${options.rotationAngle}deg)`;
        }

        // Click handler
        if (typeof options.onClick === 'function') {
            marker.addListener('click', options.onClick);
        }

        if (typeof options.onRightClick === 'function') {
            marker.addListener('rightclick', (event) => options.onRightClick(this.#normalizeMapEvent('rightclick', event)));
        }

        if (typeof options.onHover === 'function' && content) {
            content.addEventListener('mouseenter', () => options.onHover(true));
            content.addEventListener('mouseleave', () => options.onHover(false));
        }

        this.registerMarker(id, marker);
        return marker;
    }

    updateMarkerPosition(id, lat, lng, animated = true, duration = 500) {
        const marker = this._markers.get(id);
        if (!marker) return;

        const nextPosition = this.#normalizeMarkerPosition(lat, lng);
        if (!nextPosition) return;

        // Cancel any running animation for this marker
        const cancelPrev = this._animations.get(id);
        if (cancelPrev) {
            cancelPrev();
            this._animations.delete(id);
        }

        if (!animated || duration <= 0) {
            this.#setMarkerPosition(marker, nextPosition);
            return;
        }

        // Smooth animation via requestAnimationFrame interpolation
        const startPos = this.#extractMarkerPosition(marker);
        if (!startPos) {
            this.#setMarkerPosition(marker, nextPosition);
            return;
        }

        const startLat = startPos.lat;
        const startLng = startPos.lng;
        const startTime = performance.now();
        let rafId = null;
        let cancelled = false;

        const animate = (currentTime) => {
            if (cancelled) return;
            const elapsed = currentTime - startTime;
            const progress = Math.min(elapsed / duration, 1);
            // Ease-out cubic for natural deceleration
            const eased = 1 - Math.pow(1 - progress, 3);
            const currentLat = startLat + (lat - startLat) * eased;
            const currentLng = startLng + (lng - startLng) * eased;
            this.#setMarkerPosition(marker, { lat: currentLat, lng: currentLng });
            if (progress < 1) {
                rafId = requestAnimationFrame(animate);
            } else {
                this._animations.delete(id);
            }
        };

        rafId = requestAnimationFrame(animate);
        this._animations.set(id, () => {
            cancelled = true;
            if (rafId) cancelAnimationFrame(rafId);
        });
    }

    setMarkerRotation(id, degrees) {
        const marker = this._markers.get(id);
        // A classic marker's image can't turn: one drawn from `iconSvg` is drawn again, turned.
        if (marker && !marker.content && typeof marker.__iconSvg === 'function' && marker.setIcon) {
            const icon = marker.getIcon?.();
            marker.setIcon({ ...icon, url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(marker.__iconSvg(degrees))}` });
            return;
        }
        if (!marker?.content) return;
        // Apply rotation to the content element
        marker.content.style.transform = `rotate(${degrees}deg)`;
        marker.content.style.transformOrigin = 'center center';
    }

    /** See `MapManagerService.markerBox`. Null until Google has drawn the map once. */
    markerBox(id) {
        const marker = this._markers.get(id);
        const position = marker ? this.#extractMarkerPosition(marker) : null;
        const projection = position ? this.#ensureProjectionOverlay()?.getProjection?.() : null;
        const point = projection?.fromLatLngToContainerPixel?.(new google.maps.LatLng(position.lat, position.lng));
        if (!point) return null;

        // An advanced marker stands on its point; a classic one is anchored by its icon.
        if (marker.content) {
            const size = [marker.content.offsetWidth || 20, marker.content.offsetHeight || 20];
            return markerBoxAt(point, size, [size[0] / 2, size[1]]);
        }

        const icon = marker.getIcon?.();
        const size = icon?.scaledSize ?? icon?.size;
        return markerBoxAt(point, size ? [size.width, size.height] : undefined, icon?.anchor ? [icon.anchor.x, icon.anchor.y] : null);
    }

    pointBox(at) {
        if (!Number.isFinite(Number(at?.lat)) || !Number.isFinite(Number(at?.lng))) {
            return null;
        }
        const point = this.#ensureProjectionOverlay()?.getProjection?.()?.fromLatLngToContainerPixel?.(new google.maps.LatLng(at.lat, at.lng));
        return point ? markerBoxAt(point, [0, 0]) : null;
    }

    onPointer(layer, { move, out, click }) {
        const at = ({ latLng }) => ({ lat: latLng.lat(), lng: latLng.lng() });
        layer.addListener('mouseover', (event) => move(at(event)));
        layer.addListener('mousemove', (event) => move(at(event)));
        layer.addListener('mouseout', () => out());
        // The map hears nothing of a click on an area or a line.
        layer.addListener('click', (event) => click(at(event), null));
    }

    /** Show or hide a marker without taking it off the map. */
    setMarkerVisible(id, visible) {
        const marker = this._markers.get(id);
        if (!marker) return;
        if (typeof marker.setVisible === 'function') {
            marker.setVisible(Boolean(visible));
        } else if (marker.content) {
            marker.content.style.visibility = visible ? '' : 'hidden';
        }
    }

    removeMarker(id) {
        this.#pendingMarkers.delete(id);
        this.markerCards?.remove(id);
        const marker = this._markers.get(id);
        if (marker) {
            marker.__caption?.setMap(null);
            // Cancel animation
            const cancel = this._animations.get(id);
            if (cancel) {
                cancel();
                this._animations.delete(id);
            }
            if (typeof marker.setMap === 'function') {
                marker.setMap(null);
            } else {
                marker.map = null;
            }
            this._markers.delete(id);
        }
    }

    // ─── Overlays ──────────────────────────────────────────────────────────────

    addPolygon(id, coordinates, options = {}) {
        if (!this._map) return null;
        const paths = this.#normalizePolygonPaths(coordinates);
        if (!paths) return null;

        const polygon = new google.maps.Polygon({
            paths,
            map: this._map,
            strokeColor: options.color ?? '#3388ff',
            strokeWeight: options.weight ?? 3,
            strokeOpacity: 1,
            fillColor: options.fillColor ?? options.color ?? '#3388ff',
            fillOpacity: options.fillOpacity ?? 0.2,
            editable: options.editable ?? false,
            clickable: options.clickable ?? true,
            zIndex: options.zIndex ?? 1,
        });

        if (typeof options.onRightClick === 'function') {
            polygon.addListener('rightclick', (event) => {
                this._selectedOverlay = polygon;
                options.onRightClick(this.#normalizeMapEvent('rightclick', event));
            });
        }

        polygon.addListener('click', () => {
            this._selectedOverlay = polygon;
        });

        if (options.card) {
            this.bindShapeCard(id, polygon, options.card);
        }

        this.#replaceOverlay(id, polygon);
        return polygon;
    }

    addPolyline(id, coordinates, options = {}) {
        if (!this._map) return null;
        const path = this.#normalizeLinePath(coordinates);
        if (!path) return null;

        // Google draws a dashed line as a repeated dash symbol over an invisible stroke.
        const dash = options.dashed
            ? [
                  {
                      icon: { path: 'M 0,-1 0,1', strokeOpacity: options.opacity ?? 1, strokeColor: options.color ?? '#3388ff', strokeWeight: options.weight ?? 3, scale: 2 },
                      offset: '0',
                      repeat: `${(options.weight ?? 3) * 4}px`,
                  },
              ]
            : null;
        const polyline = new google.maps.Polyline({
            path,
            map: this._map,
            strokeColor: options.color ?? '#3388ff',
            strokeWeight: options.weight ?? 3,
            strokeOpacity: dash ? 0 : (options.opacity ?? 1),
            ...(dash ? { icons: dash } : {}),
            zIndex: options.zIndex ?? undefined,
            clickable: Boolean(options.card || options.onClick),
        });

        if (options.card) {
            this.bindShapeCard(id, polyline, options.card);
        } else if (typeof options.onClick === 'function') {
            polyline.addListener('click', options.onClick);
        }

        this.#replaceOverlay(id, polyline);
        return polyline;
    }

    /** Move a line drawn with addPolyline to new points, in place. */
    setPolylinePath(id, coordinates) {
        const line = this._overlays.get(id);
        const path = this.#normalizeLinePath(coordinates);
        if (line?.setPath && path) line.setPath(path);
    }

    addCircle(id, lat, lng, radiusMeters, options = {}) {
        if (!this._map) return null;
        const circle = new google.maps.Circle({
            center: { lat, lng },
            radius: radiusMeters,
            map: this._map,
            strokeColor: options.color ?? '#3388ff',
            strokeWeight: options.weight ?? 3,
            strokeOpacity: 1,
            fillColor: options.fillColor ?? options.color ?? '#3388ff',
            fillOpacity: options.fillOpacity ?? 0.2,
            editable: options.editable ?? false,
            clickable: options.clickable ?? true,
        });

        this.#replaceOverlay(id, circle);
        return circle;
    }

    removeOverlay(id) {
        this.markerCards?.remove(id);
        const overlay = this._overlays.get(id);
        if (overlay) {
            overlay.setMap(null);
            this._overlays.delete(id);
        }
    }

    async addRoutingControl(route, options = {}) {
        if (!this._map || !route?.waypoints?.length) return null;

        const handleId = options.id ?? `route:${Date.now().toString(36)}:${Math.random().toString(36).slice(2, 8)}`;
        const routeStyles = options.polylineOptions?.styles ?? null;
        const polylineIds = [];

        if (route.coordinates?.length) {
            const polylineLayers = routeStyles?.length
                ? routeStyles.map((style, index) => ({
                      id: `${handleId}:polyline:${index}`,
                      options: {
                          color: style.color,
                          weight: style.weight,
                          opacity: style.opacity,
                      },
                  }))
                : [
                      {
                          id: `${handleId}:polyline:0`,
                          options: {
                              color: options.polylineOptions?.color ?? options.color ?? '#2563eb',
                              weight: options.polylineOptions?.weight ?? 4,
                              opacity: options.polylineOptions?.opacity ?? 0.85,
                          },
                      },
                  ];

            polylineLayers.forEach(({ id, options: polylineOptions }) => {
                const polyline = this.addPolyline(id, route.coordinates, polylineOptions);
                if (polyline) {
                    polylineIds.push(id);
                }
            });
        }
        const markerIds = [];

        const markerWaypoints = options.markerWaypoints ?? route.waypoints ?? [];

        if (!options.suppressMarkers) {
            for (const [index, waypoint] of markerWaypoints.entries()) {
                const markerId = `${handleId}:marker:${index}`;
                const markerOptions = this.#buildRouteMarkerOptions(waypoint, index, route, options);
                if (markerOptions === null) continue;

                await this.addMarker(markerId, waypoint[0], waypoint[1], markerOptions);
                markerIds.push(markerId);
            }
        }

        const handle = {
            id: handleId,
            engine: route.engine,
            route,
            markerIds,
            polylineIds,
            tag: options.tag ?? null,
            raw: route.raw,
            bounds: route.bounds,
        };

        this._routingControls.set(handleId, handle);
        return handle;
    }

    removeRoutingControl(handle) {
        const resolvedHandle = typeof handle === 'string' ? this._routingControls.get(handle) : handle;
        if (!resolvedHandle) return false;

        resolvedHandle.markerIds?.forEach((id) => this.removeMarker(id));
        resolvedHandle.polylineIds?.forEach((id) => this.removeOverlay(id));
        this._routingControls.delete(resolvedHandle.id);
        return true;
    }

    positionWaypoints(waypointsOrBounds, options = {}) {
        if (!this._map) return null;

        const isBounds = options.isBounds === true;
        const bounds = isBounds ? waypointsOrBounds : null;
        const waypoints = isBounds ? null : waypointsOrBounds;
        const paddingBottomRight = options.paddingBottomRight ?? [300, 0];
        const singlePointZoom = options.singlePointZoom ?? 18;
        const maxZoom = options.maxZoom ?? (isArray(waypoints) && waypoints.length === 2 ? 15 : 14);
        const panBy = options.panBy ?? [0, 0];

        if (isArray(waypoints) && waypoints.length === 1) {
            this.flyTo(waypoints[0][0], waypoints[0][1], singlePointZoom, { animate: true });
            google.maps.event.addListenerOnce(this._map, 'idle', () => this.panBy(panBy[0], panBy[1]));
            return true;
        }

        if (bounds || (isArray(waypoints) && waypoints.length > 1)) {
            this.fitBounds(bounds ?? waypoints, {
                ...(options.paddingTopLeft ? { paddingTopLeft: options.paddingTopLeft } : {}),
                paddingBottomRight,
                maxZoom,
                animate: true,
            });
            google.maps.event.addListenerOnce(this._map, 'idle', () => this.panBy(panBy[0], panBy[1]));
            return true;
        }

        return null;
    }

    #getConfig() {
        try {
            const owner = getOwner(this);
            const config = owner?.resolveRegistration('config:environment');
            return config?.['@fleetbase/fleetops-engine'] ?? config ?? null;
        } catch {
            return null;
        }
    }

    removeLayer(layer) {
        if (!layer) return;

        if (typeof layer.setMap === 'function') {
            layer.setMap(null);
        } else if ('map' in layer) {
            layer.map = null;
        }

        this._draftOverlays.delete(layer);
        this._pendingDeletedDrafts.delete(layer);
        if (this._selectedOverlay === layer) {
            this._selectedOverlay = null;
        }
    }

    // ─── Layer Visibility ──────────────────────────────────────────────────────

    showLayer(layer) {
        if (!layer) return;
        if (typeof layer.setMap === 'function') {
            layer.setMap(this._map);
        } else if (layer.map === null) {
            layer.map = this._map;
        }
        this.#syncOverlayPresentation(layer);
        layer.__hidden = false;
    }

    hideLayer(layer) {
        if (!layer) return;
        if (typeof layer.setMap === 'function') {
            layer.setMap(null);
        } else {
            layer.map = null;
        }
        layer.__hidden = true;
    }

    isLayerHidden(layer) {
        if (!layer) return true;
        return layer.__hidden === true;
    }

    isLayerVisible(layer) {
        return !this.isLayerHidden(layer);
    }

    // ─── Drawing Tools ─────────────────────────────────────────────────────────

    enableDrawingMode(type, options = {}) {
        if (!this._drawTool) {
            debug('[GoogleMapsAdapter] Draw tool not initialized');
            return;
        }

        this._drawTool.enable(type);
        this._drawingOnCreate = typeof options.onCreate === 'function' ? options.onCreate : null;
    }

    disableDrawingMode() {
        this._drawTool?.disable();
        this._drawingOnCreate = null;
        // Fire normalized event for listeners
        this.#fireNormalizedEvent('draw:drawstop', {});
    }

    showDrawControl(config = {}) {
        this._drawControlConfig = config;
        this.#ensureDrawToolbar();

        if (this._drawControlEl) {
            this._drawControlEl.style.display = '';
        }

        this.#applyDrawToolbarConfig(config);

        if (config?.defaultMode) {
            this.enableDrawingMode(config.defaultMode);
        }
    }

    hideDrawControl() {
        if (this._drawControlEl) {
            this._drawControlEl.style.display = 'none';
        }
        this._drawActionEl?.remove();
        this._drawActionEl = null;
        this.#restorePendingDeletedDrafts();
        this.disableDrawingMode();
    }

    // ─── Context Menus ─────────────────────────────────────────────────────────

    registerContextMenu(target, items) {
        this._contextMenus.set(target, items);
    }

    removeContextMenu(target) {
        this._contextMenus.delete(target);
        const el = this._contextMenuEls.get(target);
        if (el) {
            el.remove();
            this._contextMenuEls.delete(target);
        }
    }

    getContextMenuItems(target) {
        return this._contextMenus.get(target) ?? [];
    }

    showContextMenu(event, items = []) {
        const latlng = event?.latlng;
        if (!latlng || !items.length) return;
        this.closeContextMenu();
        this.#renderContextMenu(event?.originalEvent, latlng, items);
    }

    closeContextMenu() {
        this._contextMenuCleanup?.();
        this._contextMenuCleanup = null;
    }

    // ─── Events ────────────────────────────────────────────────────────────────

    on(event, handler) {
        if (!this._map) return;
        const gmEvent = this.#normalizeEvent(event);

        if (gmEvent.startsWith('draw:')) {
            if (!this._eventListeners.has(event)) {
                this._eventListeners.set(event, []);
            }

            this._eventListeners.get(event).push({ handler });
        } else {
            const listener = this._map.addListener(gmEvent, (e) => {
                handler(this.#normalizeMapEvent(event, e));
            });
            if (!this._eventListeners.has(event)) {
                this._eventListeners.set(event, []);
            }
            this._eventListeners.get(event).push({ handler, listener });
        }
    }

    off(event, handler) {
        const listeners = this._eventListeners.get(event) ?? [];
        const entry = listeners.find((e) => e.handler === handler);
        if (entry) {
            if (entry.listener) {
                google.maps.event.removeListener(entry.listener);
            }
            this._eventListeners.set(
                event,
                listeners.filter((e) => e !== entry)
            );
        }
    }

    once(event, handler) {
        if (!this._map) return;
        if (event.startsWith('draw:')) {
            const wrappedHandler = (payload) => {
                this.off(event, wrappedHandler);
                handler(payload);
            };

            this.on(event, wrappedHandler);
            return wrappedHandler;
        }

        const gmEvent = this.#normalizeEvent(event);
        const listener = google.maps.event.addListenerOnce(this._map, gmEvent, (e) => {
            handler(this.#normalizeMapEvent(event, e));
        });
        return listener;
    }

    // ─── Utilities ─────────────────────────────────────────────────────────────

    distanceBetween(lat1, lng1, lat2, lng2) {
        return google.maps.geometry.spherical.computeDistanceBetween(new google.maps.LatLng(lat1, lng1), new google.maps.LatLng(lat2, lng2));
    }

    addGeoJson(id, geojson, options = {}) {
        if (!this._map) return null;
        const dataLayer = new google.maps.Data({ map: this._map });
        dataLayer.addGeoJson(geojson);
        if (options.style) {
            dataLayer.setStyle(options.style);
        }
        this._geojsonLayers.set(id, dataLayer);
        return dataLayer;
    }

    removeGeoJson(id) {
        const layer = this._geojsonLayers.get(id);
        if (layer) {
            layer.setMap(null);
            this._geojsonLayers.delete(id);
        }
    }

    setTileLayer(url, options = {}) {
        if (!this._map) return;
        if (this._customTileLayer) {
            this._map.overlayMapTypes.clear();
        }
        // Create a custom ImageMapType for the tile URL
        this._customTileLayer = new google.maps.ImageMapType({
            getTileUrl: (coord, zoom) => {
                return url
                    .replace('{z}', zoom)
                    .replace('{x}', coord.x)
                    .replace('{y}', coord.y)
                    .replace('{s}', ['a', 'b', 'c'][Math.floor(Math.random() * 3)]);
            },
            tileSize: new google.maps.Size(256, 256),
            name: options.name ?? 'Custom Tiles',
            opacity: options.opacity ?? 1,
        });
        this._map.overlayMapTypes.insertAt(0, this._customTileLayer);
    }

    /** One shape per id: the one before comes off the map, where nothing could reach it any more. */
    #replaceOverlay(id, shape) {
        const before = this._overlays.get(id);
        if (before && before !== shape) {
            this.#takeOff(before);
        }
        this._overlays.set(id, shape);
    }

    #takeOff(object) {
        object.__caption?.setMap(null);
        if (typeof object.setMap === 'function') {
            object.setMap(null);
        } else {
            object.map = null;
        }
    }

    registerMarker(id, markerObject) {
        const before = this._markers.get(id);
        if (before && before !== markerObject) {
            this.#takeOff(before);
        }
        return super.registerMarker(id, markerObject);
    }

    registerPolygon(id, polygonObject) {
        return super.registerPolygon(id, polygonObject);
    }

    showCoordinates(event) {
        const lat = event?.latlng?.lat ?? event?.latlng?.lat?.();
        const lng = event?.latlng?.lng ?? event?.latlng?.lng?.();

        return { lat, lng };
    }

    centerMap(event) {
        const lat = event?.latlng?.lat ?? event?.latlng?.lat?.();
        const lng = event?.latlng?.lng ?? event?.latlng?.lng?.();

        if (Number.isFinite(lat) && Number.isFinite(lng)) {
            this._map?.panTo({ lat, lng });
        }
    }

    toggleDrawControl() {
        this.#ensureDrawToolbar();
        if (!this._drawControlEl) return;

        const isHidden = this._drawControlEl.style.display === 'none' || this._drawControlEl.style.display === '';
        if (!isHidden) {
            this.hideDrawControl();
            return;
        }

        this.showDrawControl(
            this._drawControlConfig ?? {
                tools: ['polygon', 'circle', 'rectangle'],
                allowEdit: true,
                allowDelete: true,
                defaultMode: null,
            }
        );
    }

    editPolygon(layer, { focusBounds = null, hint = null, saveText = 'Save', cancelText = 'Cancel' } = {}) {
        if (!layer || typeof layer.setEditable !== 'function') {
            return Promise.resolve({ type: 'unsupported' });
        }

        const originalState = this.#captureOverlayState(layer);
        if (!originalState) {
            return Promise.resolve({ type: 'unsupported' });
        }

        if (focusBounds) {
            try {
                this.fitBounds(focusBounds, { paddingBottomRight: [0, 0], maxZoom: 16, animate: true });
            } catch {
                // noop
            }
        }

        layer.setEditable(true);
        const cleanupActionBar = this.#showEditActionBar({
            hint,
            saveText,
            cancelText,
            onSave: () => {
                const geoJson = this.#geoJsonFromOverlay(layer);
                finalize({
                    type: 'edited',
                    layer,
                    geoJson,
                    toGeoJSON: () => geoJson,
                });
            },
            onCancel: () => {
                this.#restoreOverlayState(layer, originalState);
                finalize({ type: 'cancel' });
            },
        });

        let settled = false;
        const finalize = (result) => {
            if (settled) return;
            settled = true;
            layer.setEditable(false);
            cleanupActionBar?.();
            resolve(result);
        };

        let resolve;
        return new Promise((promiseResolve) => {
            resolve = promiseResolve;
        });
    }

    panBy(x, y = 0) {
        this._map?.panBy?.(x, y);
    }

    pinOptions(options) {
        return {
            ...options,
            content: buildWaypointMarkerContent(options.waypointLabel, options.waypointColor ?? '#2563eb', options),
            iconSize: options.iconSize ?? [32, 32],
            iconAnchor: options.iconAnchor ?? [16, 16],
            zIndexOffset: options.zIndexOffset ?? 100000,
        };
    }

    #buildRouteMarkerOptions(waypoint, index, route, options) {
        if (typeof options.createMarker === 'function') {
            const customOptions = options.createMarker(waypoint, index, route);
            if (customOptions === null || customOptions === false) {
                return null;
            }

            if (customOptions && typeof customOptions === 'object') {
                if (customOptions.waypointLabel) {
                    return this.pinOptions(customOptions);
                }

                return customOptions;
            }
        }

        return {
            iconUrl: '/assets/images/marker-icon.png',
            iconSize: [25, 41],
            iconAnchor: [12, 41],
            draggable: false,
            ...options.markerOptions,
        };
    }

    // ─── Private ───────────────────────────────────────────────────────────────

    /**
     * Load the Google Maps JavaScript API dynamically.
     * Uses the configured API key from environment config.
     *
     * @param {Object} options
     * @returns {Promise<void>}
     */
    async #loadGoogleMapsApi(options = {}) {
        if (this._apiLoaded || (typeof google !== 'undefined' && google.maps)) {
            this._apiLoaded = true;
            return;
        }

        const apiKey = options.apiKey ?? '';

        if (!apiKey) {
            debug('[GoogleMapsAdapter] Warning: No Google Maps API key configured.');
        }

        return new Promise((resolve, reject) => {
            if (typeof google !== 'undefined' && google.maps) {
                this._apiLoaded = true;
                resolve();
                return;
            }

            const callbackName = `__fleetops_gmaps_cb_${Date.now()}`;
            window[callbackName] = () => {
                this._apiLoaded = true;
                delete window[callbackName];
                resolve();
            };

            const script = document.createElement('script');
            script.src = `https://maps.googleapis.com/maps/api/js?key=${apiKey}&libraries=geometry,marker,routes&callback=${callbackName}&loading=async`;
            script.async = true;
            script.onerror = () => reject(new Error('[GoogleMapsAdapter] Failed to load Google Maps API'));
            document.head.appendChild(script);
        });
    }

    /**
     * Set up the draw tool (off until a mode is enabled). Google removed the Drawing
     * Library's DrawingManager in 3.65, so shapes are drawn with GoogleMapsDrawTool.
     */
    #initDrawTool() {
        const shapeOptions = {
            strokeColor: '#3388ff',
            fillColor: '#3388ff',
            fillOpacity: 0.2,
            strokeWeight: 3,
            editable: true,
            clickable: true,
        };

        this._drawTool = new GoogleMapsDrawTool(this._map, {
            shapeOptions: { polygon: shapeOptions, rectangle: shapeOptions, circle: shapeOptions },
            // Areas already on the map stop taking clicks while drawing, so a shape can be drawn over them.
            getOverlays: () => [...this._overlays.values(), ...this._draftOverlays],
            onComplete: ({ type, overlay }) => {
                const geoJson = this.#overlayToGeoJson(overlay, type);
                this._selectedOverlay = overlay;
                this._draftOverlays.add(overlay);
                overlay.__overlayType = type;
                this.#bindOverlaySelection(overlay);

                const normalizedEvent = {
                    layerType: type,
                    layer: overlay,
                    geoJson,
                    toGeoJSON: () => geoJson,
                };

                this._drawingOnCreate?.(normalizedEvent);
                this.#fireNormalizedEvent('draw:created', normalizedEvent);
            },
        });
    }

    #ensureDrawToolbar() {
        if (this._drawControlEl || !this._map) return;

        const topOffset = this.#getToolbarTopOffset();
        const container = document.createElement('div');
        container.className = 'fleetops-google-draw';
        container.style.cssText = `
            position:absolute;
            top:${topOffset}px;
            right:16px;
            z-index:5;
            display:none;
            pointer-events:none;
        `;

        const toolSection = document.createElement('div');
        toolSection.className = 'fleetops-google-draw-section';
        const toolGroup = document.createElement('div');
        toolGroup.className = 'fleetops-google-draw-toolbar fleetops-google-draw-toolbar-top fleetops-google-draw-bar';

        const actionSection = document.createElement('div');
        actionSection.className = 'fleetops-google-draw-section';
        const actionGroup = document.createElement('div');
        actionGroup.className = 'fleetops-google-draw-toolbar fleetops-google-draw-bar';

        toolSection.appendChild(toolGroup);
        actionSection.appendChild(actionGroup);
        container.appendChild(toolSection);
        container.appendChild(actionSection);
        this._drawControlEl = container;
        this._drawControlEl.__toolGroup = toolGroup;
        this._drawControlEl.__actionGroup = actionGroup;
        this._drawControlEl.__toolSection = toolSection;
        this._drawControlEl.__actionSection = actionSection;
        this._map.getDiv()?.appendChild(container);
    }

    #applyDrawToolbarConfig(config = {}) {
        if (!this._drawControlEl) return;

        this._drawControlEl.style.top = `${this.#getToolbarTopOffset()}px`;
        const toolGroup = this._drawControlEl.__toolGroup;
        const actionGroup = this._drawControlEl.__actionGroup;
        const actionSection = this._drawControlEl.__actionSection;
        toolGroup.innerHTML = '';
        actionGroup.innerHTML = '';

        const tools = config.tools ?? ['polygon', 'circle', 'rectangle'];
        const toolButtons = [
            ['polygon', '▱'],
            ['rectangle', '▭'],
            ['circle', '◉'],
        ];

        toolButtons
            .filter(([tool]) => tools.includes(tool))
            .forEach(([tool, icon]) => {
                toolGroup.appendChild(
                    this.#createToolbarButton(icon, tool, `fleetops-google-draw-draw-${tool}`, () => {
                        this.enableDrawingMode(tool);
                    })
                );
            });

        if (config.allowEdit) {
            actionGroup.appendChild(
                this.#createToolbarButton('✎', 'edit', 'fleetops-google-draw-edit-edit', () => {
                    this.#editSelectedOverlay();
                })
            );
        }

        if (config.allowDelete) {
            actionGroup.appendChild(
                this.#createToolbarButton('🗑', 'delete', 'fleetops-google-draw-edit-remove', () => {
                    this.#deleteSelectedOverlay();
                })
            );
        }

        actionSection.style.display = config.allowEdit || config.allowDelete ? '' : 'none';

        // The prompt leads the bar, so it says what to draw where the tools are (E1).
        this._drawControlEl.__hintSection?.remove();
        this._drawControlEl.__hintSection = null;
        if (config.hint) {
            const hintSection = this.#createHint(config.hint);
            hintSection.classList.add('fleetops-google-draw-section');
            this._drawControlEl.insertBefore(hintSection, this._drawControlEl.firstChild);
            this._drawControlEl.__hintSection = hintSection;
        }

        // A text "Cancel" ends the drawing session when the caller can (E1).
        this._drawControlEl.__cancelSection?.remove();
        this._drawControlEl.__cancelSection = null;
        if (typeof config.onCancel === 'function') {
            const cancelSection = document.createElement('div');
            cancelSection.className = 'fleetops-google-draw-section fleetops-google-draw-cancel-section';
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'fleetops-google-draw-cancel';
            cancel.textContent = config.cancelText ?? 'Cancel';
            cancel.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                config.onCancel();
            });
            cancelSection.appendChild(cancel);
            this._drawControlEl.appendChild(cancelSection);
            this._drawControlEl.__cancelSection = cancelSection;
        }
    }

    #createToolbarButton(icon, label, className, onClick) {
        const button = document.createElement('a');
        button.href = '#';
        button.className = className;
        button.setAttribute('aria-label', label);
        button.title = label;
        const srOnly = document.createElement('span');
        srOnly.className = 'sr-only';
        srOnly.textContent = label;
        button.appendChild(srOnly);
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            onClick?.();
        });
        return button;
    }

    #showEditActionBar({ onSave, onCancel, onClearAll = null, hint = null, saveText = 'Save', cancelText = 'Cancel' }) {
        this._drawActionEl?.remove();

        const topOffset = this.#getToolbarTopOffset() + 90;
        const actionBar = document.createElement('ul');
        actionBar.className = 'fleetops-google-draw-actions fleetops-google-draw-actions-top';
        actionBar.style.cssText = `
            position:absolute;
            top:${topOffset}px;
            right:78px;
            z-index:6;
            display:flex;
        `;

        if (hint) {
            const hintItem = this.#createHint(hint, 'li');
            actionBar.appendChild(hintItem);
        }

        const save = this.#createActionButton(saveText, onSave);
        save.firstChild?.classList.add('is-primary');
        const cancel = this.#createActionButton(cancelText, onCancel);
        const clearAll = typeof onClearAll === 'function' ? this.#createActionButton('Clear All', onClearAll) : null;
        actionBar.appendChild(cancel);
        if (clearAll) {
            actionBar.appendChild(clearAll);
        }
        actionBar.appendChild(save);

        this._drawActionEl = actionBar;
        this._map?.getDiv()?.appendChild(actionBar);

        // Escape leaves the edit as Cancel does.
        const onKeydown = (event) => {
            if (event.key === 'Escape' && actionBar.isConnected) {
                event.stopPropagation();
                onCancel?.();
            }
        };
        document.addEventListener('keydown', onKeydown);

        return () => {
            document.removeEventListener('keydown', onKeydown);
            actionBar.remove();
            if (this._drawActionEl === actionBar) {
                this._drawActionEl = null;
            }
        };
    }

    #createHint(text, tagName = 'div') {
        const hint = document.createElement(tagName);
        hint.className = 'fleetops-google-draw-hint';
        hint.setAttribute('role', 'status');
        hint.textContent = text;
        return hint;
    }

    #createActionButton(label, onClick) {
        const item = document.createElement('li');
        const button = document.createElement('a');
        button.href = '#';
        button.textContent = label;
        button.className = 'fleetops-google-draw-action-link';
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            onClick?.();
        });
        item.appendChild(button);
        return item;
    }

    #editSelectedOverlay() {
        const layer = this._selectedOverlay;
        if (!layer || !this._draftOverlays.has(layer) || typeof layer.setEditable !== 'function') return;

        const originalState = this.#captureOverlayState(layer);
        if (!originalState) return;

        layer.setEditable(true);

        const cleanupActionBar = this.#showEditActionBar({
            onSave: () => {
                const geoJson = this.#geoJsonFromOverlay(layer);
                layer.setEditable(false);
                cleanupActionBar?.();
                this.#fireNormalizedEvent('draw:edited', {
                    type: 'draw:edited',
                    layer,
                    layerType: layer.__overlayType ?? 'polygon',
                    geoJson,
                    toGeoJSON: () => geoJson,
                });
            },
            onCancel: () => {
                this.#restoreOverlayState(layer, originalState);
                layer.setEditable(false);
                cleanupActionBar?.();
            },
        });
    }

    #deleteSelectedOverlay() {
        const layer = this._selectedOverlay;
        if (!layer || !this._draftOverlays.has(layer)) return;

        this._pendingDeletedDrafts.add(layer);
        this.hideLayer(layer);

        const cleanupActionBar = this.#showEditActionBar({
            onSave: () => {
                const deletedLayers = Array.from(this._pendingDeletedDrafts);

                deletedLayers.forEach((draftLayer) => {
                    const geoJson = this.#geoJsonFromOverlay(draftLayer);
                    this._draftOverlays.delete(draftLayer);
                    this._pendingDeletedDrafts.delete(draftLayer);
                    this.#fireNormalizedEvent('draw:deleted', {
                        type: 'draw:deleted',
                        layer: draftLayer,
                        layerType: draftLayer.__overlayType ?? 'polygon',
                        geoJson,
                        toGeoJSON: () => geoJson,
                    });
                });

                this._selectedOverlay = null;
                cleanupActionBar?.();
            },
            onCancel: () => {
                this.#restorePendingDeletedDrafts();
                cleanupActionBar?.();
            },
            onClearAll: () => {
                this._draftOverlays.forEach((draftLayer) => {
                    this._pendingDeletedDrafts.add(draftLayer);
                    this.hideLayer(draftLayer);
                });
            },
        });
    }

    #bindOverlaySelection(layer) {
        if (!layer || typeof layer.addListener !== 'function') return;
        layer.addListener('click', () => {
            this._selectedOverlay = layer;
        });
        layer.addListener('rightclick', () => {
            this._selectedOverlay = layer;
        });
    }

    #restorePendingDeletedDrafts() {
        this._pendingDeletedDrafts.forEach((layer) => {
            this.showLayer(layer);
        });
        this._pendingDeletedDrafts.clear();
    }

    #syncOverlayPresentation(layer) {
        if (!layer) return;

        if (typeof layer.setOptions === 'function') {
            layer.setOptions({
                strokeOpacity: 1,
                fillOpacity: layer.get?.('fillOpacity') ?? 0.2,
                visible: true,
            });
        }
    }

    #normalizeBounds(bounds) {
        if (!bounds) return null;

        if (bounds instanceof google.maps.LatLngBounds) {
            return bounds;
        }

        if (
            isArray(bounds) &&
            bounds.length === 2 &&
            isArray(bounds[0]) &&
            typeof bounds[0][0] === 'number' &&
            typeof bounds[0][1] === 'number' &&
            typeof bounds[1]?.[0] === 'number' &&
            typeof bounds[1]?.[1] === 'number'
        ) {
            const [[swLat, swLng], [neLat, neLng]] = bounds;
            return new google.maps.LatLngBounds(new google.maps.LatLng(swLat, swLng), new google.maps.LatLng(neLat, neLng));
        }

        const flatPoints = [];
        this.#collectBoundPoints(bounds, flatPoints);
        if (flatPoints.length === 0) return null;

        const normalizedBounds = new google.maps.LatLngBounds();
        flatPoints.forEach((point) => normalizedBounds.extend(point));
        return normalizedBounds;
    }

    #collectBoundPoints(input, points) {
        if (!input) return;

        if (isArray(input)) {
            if (input.length >= 2 && typeof input[0] === 'number' && typeof input[1] === 'number') {
                points.push({ lat: Number(input[0]), lng: Number(input[1]) });
                return;
            }

            input.forEach((entry) => this.#collectBoundPoints(entry, points));
            return;
        }

        if (typeof input.lat === 'number' && typeof input.lng === 'number') {
            points.push({ lat: input.lat, lng: input.lng });
        }
    }

    #captureOverlayState(layer) {
        if (typeof layer.getPath === 'function') {
            return {
                type: 'polygon',
                paths: layer
                    .getPath()
                    .getArray()
                    .map((point) => ({ lat: point.lat(), lng: point.lng() })),
            };
        }

        if (typeof layer.getBounds === 'function') {
            const bounds = layer.getBounds();
            return {
                type: 'rectangle',
                bounds: {
                    north: bounds.getNorthEast().lat(),
                    east: bounds.getNorthEast().lng(),
                    south: bounds.getSouthWest().lat(),
                    west: bounds.getSouthWest().lng(),
                },
            };
        }

        if (typeof layer.getCenter === 'function' && typeof layer.getRadius === 'function') {
            const center = layer.getCenter();
            return {
                type: 'circle',
                center: { lat: center.lat(), lng: center.lng() },
                radius: layer.getRadius(),
            };
        }

        return null;
    }

    #restoreOverlayState(layer, state) {
        if (!layer || !state) return;

        if (state.type === 'polygon') {
            layer.setPath(state.paths);
            return;
        }

        if (state.type === 'rectangle') {
            layer.setBounds(state.bounds);
            return;
        }

        if (state.type === 'circle') {
            layer.setCenter(state.center);
            layer.setRadius(state.radius);
        }
    }

    /**
     * Convert a Google Maps overlay to the same geometry contract used by the
     * pre-agnostic Leaflet flow wherever possible.
     *
     * @param {*} overlay
     * @param {string} type
     * @returns {Object|null}
     */
    #overlayToGeoJson(overlay, type) {
        if (type === 'polygon') {
            const path = overlay.getPath().getArray();
            const coords = path.map((p) => [p.lng(), p.lat()]);
            coords.push(coords[0]); // Close the ring
            return new Polygon([coords]);
        }

        if (type === 'rectangle') {
            const bounds = overlay.getBounds();
            const ne = bounds.getNorthEast();
            const sw = bounds.getSouthWest();
            const coords = [
                [sw.lng(), sw.lat()],
                [ne.lng(), sw.lat()],
                [ne.lng(), ne.lat()],
                [sw.lng(), ne.lat()],
                [sw.lng(), sw.lat()],
            ];

            return new Polygon([coords]);
        }

        if (type === 'circle') {
            const center = overlay.getCenter();
            const radius = overlay.getRadius();
            return new Circle([center.lng(), center.lat()], radius);
        }

        if (type === 'polyline') {
            const path = overlay.getPath().getArray();
            const coords = path.map((p) => [p.lng(), p.lat()]);
            return new Feature({
                type: 'Feature',
                geometry: { type: 'LineString', coordinates: coords },
                properties: {},
            });
        }

        return null;
    }

    #geoJsonFromOverlay(overlay) {
        if (!overlay) return null;

        if (typeof overlay.getPath === 'function') {
            return this.#overlayToGeoJson(overlay, 'polygon');
        }

        if (typeof overlay.getBounds === 'function' && typeof overlay.getCenter !== 'function') {
            return this.#overlayToGeoJson(overlay, 'rectangle');
        }

        if (typeof overlay.getCenter === 'function' && typeof overlay.getRadius === 'function') {
            return this.#overlayToGeoJson(overlay, 'circle');
        }

        return null;
    }

    /**
     * Normalize cross-provider event names to Google Maps event names.
     *
     * @param {string} event
     * @returns {string}
     */
    #normalizeEvent(event) {
        const map = {
            click: 'click',
            dblclick: 'dblclick',
            rightclick: 'rightclick',
            moveend: 'idle',
            zoomend: 'zoom_changed',
            load: 'tilesloaded',
            contextmenu: 'rightclick',
        };
        return map[event] ?? event;
    }

    /**
     * Normalize a Google Maps map event to a cross-provider event object.
     *
     * @param {string} event - Original event name
     * @param {*} gmEvent - Google Maps event object
     * @returns {Object}
     */
    #normalizeMapEvent(event, gmEvent) {
        if (!gmEvent) return { type: event };
        const latlng = gmEvent.latLng ? { lat: gmEvent.latLng.lat(), lng: gmEvent.latLng.lng() } : null;
        return {
            type: event,
            latlng,
            originalEvent: gmEvent.domEvent ?? gmEvent,
            _gmEvent: gmEvent,
        };
    }

    /**
     * Fire a normalized event to all registered listeners.
     *
     * @param {string} event
     * @param {*} data
     */
    #fireNormalizedEvent(event, data) {
        const listeners = this._eventListeners.get(event) ?? [];
        listeners.forEach(({ handler }) => {
            try {
                handler(data);
            } catch (e) {
                debug(`[GoogleMapsAdapter] Error in event handler for "${event}": ${e.message}`);
            }
        });
    }

    #getToolbarTopOffset() {
        const topbar = document.querySelector('#map-topbar-container');
        const topbarHeight = topbar?.getBoundingClientRect?.().height ?? 0;
        return Math.max(16, Math.round(topbarHeight + 12));
    }

    /**
     * Render a DOM-based context menu at the given DOM coordinates.
     *
     * @param {MouseEvent} domEvent
     * @param {google.maps.LatLng} latLng
     * @param {Array} items
     */
    #renderContextMenu(domEvent, latLng, items) {
        const latitude = typeof latLng?.lat === 'function' ? latLng.lat() : latLng?.lat;
        const longitude = typeof latLng?.lng === 'function' ? latLng.lng() : latLng?.lng;
        if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return;

        // Remove any existing context menu
        this.closeContextMenu();

        const menu = document.createElement('div');
        menu.className = 'fleetops-google-contextmenu';
        menu.style.cssText = `
            position: fixed;
            z-index: 9999;
            left: ${domEvent?.clientX ?? 0}px;
            top: ${domEvent?.clientY ?? 0}px;
        `;

        items.forEach((item) => {
            if (item.separator) {
                const sep = document.createElement('div');
                sep.className = 'fleetops-google-contextmenu-separator';
                menu.appendChild(sep);
                return;
            }
            const el = document.createElement('a');
            el.href = '#';
            el.className = 'fleetops-google-contextmenu-item';
            el.textContent = item.label;
            el.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                item.action({ latlng: { lat: latitude, lng: longitude }, domEvent });
                this.closeContextMenu();
            });
            menu.appendChild(el);
        });

        menu.setAttribute('role', 'menu');
        document.body.appendChild(menu);
        this.#keepMenuOnScreen(menu, domEvent?.clientX ?? 0, domEvent?.clientY ?? 0);

        const close = (e) => {
            if (!menu.contains(e.target)) {
                this.closeContextMenu();
            }
        };
        const onKeydown = (e) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                this.closeContextMenu();
            }
        };
        setTimeout(() => document.addEventListener('click', close), 0);
        document.addEventListener('keydown', onKeydown, true);
        this._contextMenuCleanup = () => {
            menu.remove();
            document.removeEventListener('click', close);
            document.removeEventListener('keydown', onKeydown, true);
        };
    }

    /**
     * Opens the menu toward the room it has: left of the pointer near the right edge,
     * above it near the bottom (clear of the taskbar), and scrolling when taller than
     * the window allows.
     */
    #keepMenuOnScreen(menu, x, y) {
        const margin = 8;
        const bottomInset = this.#bottomChromeInset();
        const maxHeight = Math.max(120, window.innerHeight - bottomInset - margin * 2);
        menu.style.maxHeight = `${maxHeight}px`;
        menu.style.overflowY = 'auto';

        const { width, height } = menu.getBoundingClientRect();
        let left = x;
        let top = y;
        if (left + width > window.innerWidth - margin) {
            left = Math.max(margin, x - width);
        }
        if (top + height > window.innerHeight - bottomInset - margin) {
            top = Math.max(margin, Math.min(y - height, window.innerHeight - bottomInset - margin - height));
        }
        menu.style.left = `${Math.round(left)}px`;
        menu.style.top = `${Math.round(top)}px`;
    }

    /** The height the canvas taskbar takes from the bottom of the window, if it is there. */
    #bottomChromeInset() {
        const taskbar = document.querySelector('.fb-taskbar');
        const rect = taskbar?.getBoundingClientRect?.();
        if (!rect || rect.height === 0 || rect.top >= window.innerHeight) {
            return 0;
        }
        return Math.max(0, window.innerHeight - rect.top);
    }

    #normalizeLatLngPoint(point) {
        if (point && typeof point.lat === 'number' && typeof point.lng === 'number') {
            return { lat: point.lat, lng: point.lng };
        }

        if (isArray(point) && point.length >= 2) {
            const lat = Number(point[0]);
            const lng = Number(point[1]);

            if (Number.isFinite(lat) && Number.isFinite(lng)) {
                return { lat, lng };
            }
        }

        return null;
    }

    #normalizeLinePath(coordinates) {
        if (!isArray(coordinates)) return null;

        const path = coordinates.map((point) => this.#normalizeLatLngPoint(point)).filter(Boolean);
        return path.length >= 2 ? path : null;
    }

    #normalizePolygonPaths(coordinates) {
        if (!isArray(coordinates) || coordinates.length === 0) return null;

        const firstPoint = coordinates[0];
        const hasNestedRings = isArray(firstPoint) && isArray(firstPoint[0]);
        const rings = hasNestedRings ? coordinates : [coordinates];

        const normalizedRings = rings.map((ring) => ring.map((point) => this.#normalizeLatLngPoint(point)).filter(Boolean)).filter((ring) => ring.length >= 3);

        if (normalizedRings.length === 0) {
            return null;
        }

        return normalizedRings.length === 1 ? normalizedRings[0] : normalizedRings;
    }

    #normalizeMarkerPosition(lat, lng) {
        const normalizedLat = Number(lat);
        const normalizedLng = Number(lng);

        if (!Number.isFinite(normalizedLat) || !Number.isFinite(normalizedLng)) {
            return null;
        }

        return { lat: normalizedLat, lng: normalizedLng };
    }

    #extractMarkerPosition(marker) {
        const position = marker?.position;
        if (!position) {
            return null;
        }

        if (typeof position.lat === 'function' && typeof position.lng === 'function') {
            const lat = position.lat();
            const lng = position.lng();

            if (Number.isFinite(lat) && Number.isFinite(lng)) {
                return { lat, lng };
            }
        }

        if (Number.isFinite(position.lat) && Number.isFinite(position.lng)) {
            return { lat: position.lat, lng: position.lng };
        }

        return null;
    }

    #setMarkerPosition(marker, position) {
        try {
            if (typeof marker.setPosition === 'function') {
                marker.setPosition(position);
            } else {
                marker.position = position;
                marker.__caption?.draw();
            }
        } catch (error) {
            debug(`[GoogleMapsAdapter] Failed to set marker position: ${error.message}`);
        }
    }

    #bindDragEnd(marker, { onDragEnd }) {
        if (typeof onDragEnd !== 'function') return;

        marker.addListener('dragend', (event) => {
            const { lat, lng } = event.latLng;
            onDragEnd({ lat: typeof lat === 'function' ? event.latLng.lat() : lat, lng: typeof lng === 'function' ? event.latLng.lng() : lng });
        });
    }

    #createClassicMarker(lat, lng, options = {}) {
        const position = { lat, lng };
        const markerOptions = {
            map: this._map,
            position,
            title: options.title ?? '',
            zIndex: options.zIndexOffset ?? (options.waypointLabel ? 100000 : 0),
        };

        if (options.waypointLabel) {
            markerOptions.icon = {
                url: buildWaypointMarkerSvg(options.waypointLabel, options.waypointColor ?? '#2563eb', options),
                scaledSize: new google.maps.Size(34, 34),
                anchor: new google.maps.Point(17, 17),
            };
            markerOptions.optimized = false;
        } else if (options.iconUrl) {
            const size = options.iconSize ?? [24, 24];
            markerOptions.icon = {
                url: options.iconUrl,
                size: new google.maps.Size(size[0], size[1]),
                scaledSize: new google.maps.Size(size[0], size[1]),
                origin: new google.maps.Point(0, 0),
                anchor: new google.maps.Point(size[0] / 2, size[1] / 2),
            };
            markerOptions.optimized = false;
        }

        const marker = new google.maps.Marker({ ...markerOptions, draggable: options.draggable === true });
        this.#bindDragEnd(marker, options);
        if (options.waypointLabel && (options.caption || options.isOn)) {
            this.#attachPinOverlay(marker, options);
        }
        if (typeof options.iconSvg === 'function') {
            marker.__iconSvg = options.iconSvg;
        }

        if (typeof options.onClick === 'function') {
            marker.addListener('click', options.onClick);
        }

        if (typeof options.onRightClick === 'function') {
            marker.addListener('rightclick', (event) => options.onRightClick(this.#normalizeMapEvent('rightclick', event)));
        }

        if (typeof options.onHover === 'function') {
            marker.addListener('mouseover', () => options.onHover(true));
            marker.addListener('mouseout', () => options.onHover(false));
        }

        return marker;
    }

    /**
     * A classic marker is an image, so its caption and ring are drawn over it: an overlay that
     * follows the marker and goes with it.
     */
    #attachPinOverlay(marker, { caption, isOn }) {
        const overlay = new google.maps.OverlayView();
        const element = document.createElement('div');
        element.className = 'fleetops-marker-overlay';
        element.innerHTML = `<i class="${isOn ? 'is-on' : ''}"></i>${waypointCaptionHtml(caption)}`;

        overlay.onRemove = () => element.remove();
        overlay.onAdd = () => {
            overlay.getPanes().floatPane.appendChild(element);
            captionAdded();
        };
        overlay.draw = () => {
            const point = overlay.getProjection()?.fromLatLngToDivPixel(marker.getPosition?.() ?? new google.maps.LatLng(this.#extractMarkerPosition(marker)));
            if (point) {
                element.style.left = `${point.x}px`;
                element.style.top = `${point.y}px`;
            }
        };
        overlay.setMap(this._map);
        if (typeof marker.getPosition !== 'function') {
            return overlay;
        }
        marker.addListener('position_changed', () => overlay.draw());
        marker.addListener('map_changed', () => overlay.setMap(marker.getMap()));
        marker.addListener('visible_changed', () => (element.hidden = !marker.getVisible()));
        return overlay;
    }

    /**
     * Draws a marker larger, on a round badge with a ring (`mapManager.setMarkerFocus`). An
     * advanced marker's drawing is an element, styled by a class; a classic marker is an
     * image, so it is drawn larger over a badge that follows it.
     *
     * @param {String} id
     * @param {Boolean} on
     */
    setMarkerFocus(id, on) {
        const marker = this.getMarker(id);
        if (!marker) {
            return;
        }
        if (marker.content) {
            marker.content.classList.toggle('fleetops-map-marker-focus', on);
            return;
        }
        if (on && !marker.__focusBadge) {
            marker.__focusBadge = this.#attachFocusBadge(marker);
            const icon = marker.getIcon?.();
            if (icon?.url && !icon.url.startsWith('data:')) {
                marker.__focusIcon = icon;
                marker.__focusZIndex = marker.getZIndex?.();
                marker.setIcon({ ...icon, size: new google.maps.Size(26, 26), scaledSize: new google.maps.Size(26, 26), anchor: new google.maps.Point(13, 13) });
                marker.setZIndex?.(100001);
            }
        } else if (!on && marker.__focusBadge) {
            marker.__focusBadge.listeners.forEach((listener) => listener.remove());
            marker.__focusBadge.setMap(null);
            marker.__focusBadge = null;
            if (marker.__focusIcon) {
                marker.setIcon(marker.__focusIcon);
                marker.setZIndex?.(marker.__focusZIndex);
                marker.__focusIcon = null;
            }
        }
    }

    /** The round badge under a classic marker drawn larger: an overlay that follows it. */
    #attachFocusBadge(marker) {
        const overlay = new google.maps.OverlayView();
        const element = document.createElement('div');
        element.className = 'fleetops-map-marker-badge';
        const draw = () => {
            const point = overlay.getProjection()?.fromLatLngToDivPixel(marker.getPosition());
            if (point) {
                element.style.left = `${point.x}px`;
                element.style.top = `${point.y}px`;
            }
        };
        overlay.onRemove = () => element.remove();
        overlay.onAdd = () => overlay.getPanes().overlayLayer.appendChild(element);
        overlay.draw = draw;
        overlay.element = element;
        overlay.setMap(marker.getMap());
        overlay.listeners = [
            marker.addListener('position_changed', draw),
            marker.addListener('map_changed', () => overlay.setMap(marker.getMap())),
            marker.addListener('visible_changed', () => (element.hidden = !marker.getVisible())),
        ];
        return overlay;
    }

    drawMarkerCaption(marker, caption) {
        const html = waypointCaptionHtml(caption);
        if (marker.__captionHtml === html) {
            return;
        }
        marker.__caption?.setMap(null);
        marker.__captionHtml = html;
        marker.__caption = html ? this.#attachPinOverlay(marker, { caption }) : null;
    }

    #ensureProjectionOverlay() {
        if (this._projectionOverlay || !this._map) {
            return this._projectionOverlay;
        }

        const overlayView = new google.maps.OverlayView();

        overlayView.onAdd = () => {};
        overlayView.draw = () => {};
        overlayView.onRemove = () => {};

        overlayView.setMap(this._map);

        this._projectionOverlay = overlayView;

        return overlayView;
    }
}
