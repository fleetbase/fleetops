/* global google */
/**
 * Draws polygons, rectangles and circles on a Google map.
 *
 * Google removed the Drawing Library's DrawingManager from the Maps JavaScript API
 * (3.65 onwards its constructor throws), so the Google adapter draws geofences with
 * this tool instead, built on the map's own mouse events and plain overlays.
 *
 *   - polygon: click to place each corner; click the first corner, or double-click,
 *     to close the shape. Backspace takes back the last corner.
 *   - rectangle / circle: press and drag, or click once to anchor and again to finish.
 *   - Escape drops the shape being drawn (the mode stays on).
 *
 * While a mode is on, the map shows a crosshair, double-click does not zoom, and the
 * overlays already on the map (`getOverlays`) stop taking clicks, so a shape can be
 * drawn over a service area. Everything is put back when the mode ends.
 */

/** How close (in pixels) a click must land to the first corner to close a polygon. */
const CLOSE_DISTANCE_PX = 10;

/** How far (in pixels) the mouse must move while pressed for a press to count as a drag. */
const DRAG_DISTANCE_PX = 4;

export const DRAW_TYPES = ['polygon', 'rectangle', 'circle'];

export default class GoogleMapsDrawTool {
    /** @type {string|null} The shape being drawn, or null when no mode is on. */
    mode = null;

    #map;
    #shapeOptions;
    #getOverlays;
    #onComplete;
    #listeners = [];
    #projector = null;
    #restoreMapOptions = null;
    #disabledOverlays = [];

    // polygon state
    #vertices = [];
    #vertexDots = [];
    #preview = null;

    // rectangle / circle state
    #anchor = null;
    #pressPixel = null;
    #dragged = false;

    /**
     * @param {google.maps.Map} map
     * @param {Object} options
     * @param {Object} [options.shapeOptions] Options per type for the finished shape: `{ polygon, rectangle, circle }`.
     * @param {Function} [options.getOverlays] Returns the overlays on the map that should stop taking clicks while drawing.
     * @param {Function} options.onComplete Called with `{ type, overlay }` once a shape is finished.
     */
    constructor(map, { shapeOptions = {}, getOverlays = null, onComplete } = {}) {
        this.#map = map;
        this.#shapeOptions = shapeOptions;
        this.#getOverlays = typeof getOverlays === 'function' ? getOverlays : () => [];
        this.#onComplete = onComplete;
        this.#projector = new google.maps.OverlayView();
        this.#projector.onAdd = () => {};
        this.#projector.draw = () => {};
        this.#projector.onRemove = () => {};
        this.#projector.setMap(map);
    }

    get isDrawing() {
        return this.mode !== null;
    }

    /** Turns on drawing `type` ('polygon' | 'rectangle' | 'circle'); any other value turns drawing off. */
    enable(type) {
        this.disable();
        if (!DRAW_TYPES.includes(type) || !this.#map) return;

        this.mode = type;
        this.#takeMap();

        if (type === 'polygon') {
            this.#listen(this.#map, 'click', (event) => this.#polygonClick(event));
            this.#listen(this.#map, 'dblclick', (event) => this.#polygonDoubleClick(event));
            this.#listen(this.#map, 'mousemove', (event) => this.#polygonMove(event));
        } else {
            this.#listen(this.#map, 'mousedown', (event) => this.#boxDown(event));
            this.#listen(this.#map, 'mousemove', (event) => this.#boxMove(event));
            this.#listen(this.#map, 'mouseup', (event) => this.#boxUp(event));
        }

        const onKeydown = (event) => this.#keydown(event);
        document.addEventListener('keydown', onKeydown);
        this.#listeners.push(() => document.removeEventListener('keydown', onKeydown));
    }

    /** Turns drawing off, dropping any unfinished shape and giving the map back. */
    disable() {
        this.#clearShape();
        this.#listeners.forEach((remove) => remove());
        this.#listeners = [];
        this.#giveBackMap();
        this.mode = null;
    }

    destroy() {
        this.disable();
        this.#projector?.setMap(null);
        this.#projector = null;
        this.#map = null;
    }

    // ─── Map hand-over ──────────────────────────────────────────────────────────

    #takeMap() {
        const map = this.#map;
        const previous = {
            draggableCursor: map.get('draggableCursor') ?? null,
            disableDoubleClickZoom: map.get('disableDoubleClickZoom') ?? false,
            draggable: map.get('draggable') ?? true,
        };
        // A rectangle or circle is pressed and dragged out, so the map must not pan meanwhile.
        const panLocked = this.mode !== 'polygon';
        map.setOptions({ draggableCursor: 'crosshair', disableDoubleClickZoom: true, ...(panLocked ? { draggable: false } : {}) });
        this.#restoreMapOptions = () => map.setOptions(previous);

        for (const overlay of this.#getOverlays() ?? []) {
            if (overlay && typeof overlay.get === 'function' && typeof overlay.setOptions === 'function' && overlay.get('clickable') !== false) {
                overlay.setOptions({ clickable: false });
                this.#disabledOverlays.push(overlay);
            }
        }
    }

    #giveBackMap() {
        this.#restoreMapOptions?.();
        this.#restoreMapOptions = null;
        this.#disabledOverlays.forEach((overlay) => overlay.setOptions({ clickable: true }));
        this.#disabledOverlays = [];
    }

    #listen(target, eventName, handler) {
        const listener = google.maps.event.addListener(target, eventName, handler);
        this.#listeners.push(() => google.maps.event.removeListener(listener));
    }

    #keydown(event) {
        const target = event.target;
        if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;

        if (event.key === 'Escape' && this.#hasShape()) {
            event.stopPropagation();
            this.#clearShape();
            return;
        }

        if (event.key === 'Backspace' && this.mode === 'polygon' && this.#vertices.length) {
            event.preventDefault();
            this.#vertices.pop();
            this.#vertexDots.pop()?.setMap(null);
            this.#updatePolygonPreview(null);
        }
    }

    #hasShape() {
        return this.#vertices.length > 0 || this.#anchor !== null;
    }

    #clearShape() {
        this.#vertices = [];
        this.#vertexDots.forEach((dot) => dot.setMap(null));
        this.#vertexDots = [];
        this.#preview?.setMap(null);
        this.#preview = null;
        this.#anchor = null;
        this.#pressPixel = null;
        this.#dragged = false;
    }

    // ─── Polygon ────────────────────────────────────────────────────────────────

    #polygonClick(event) {
        const latLng = event?.latLng;
        if (!latLng) return;

        if (this.#vertices.length >= 3 && this.#pixelDistance(latLng, this.#vertices[0]) <= CLOSE_DISTANCE_PX) {
            this.#finishPolygon();
            return;
        }

        this.#vertices.push(latLng);
        this.#vertexDots.push(this.#createVertexDot(latLng, this.#vertices.length === 1));
        this.#updatePolygonPreview(latLng);
    }

    #polygonDoubleClick() {
        // The double-click's second click placed a corner on top of the last; it is not a corner of its own.
        const count = this.#vertices.length;
        if (count >= 2 && this.#pixelDistance(this.#vertices[count - 1], this.#vertices[count - 2]) <= DRAG_DISTANCE_PX) {
            this.#vertices.pop();
            this.#vertexDots.pop()?.setMap(null);
        }

        if (this.#vertices.length >= 3) {
            this.#finishPolygon();
        }
    }

    #polygonMove(event) {
        if (!this.#vertices.length || !event?.latLng) return;
        this.#updatePolygonPreview(event.latLng);
    }

    #updatePolygonPreview(cursor) {
        if (!this.#vertices.length) {
            this.#preview?.setMap(null);
            this.#preview = null;
            return;
        }

        const path = cursor ? [...this.#vertices, cursor] : [...this.#vertices];
        if (!this.#preview) {
            this.#preview = new google.maps.Polygon({ ...this.#previewOptions('polygon'), map: this.#map });
        }
        this.#preview.setPath(path);
    }

    #finishPolygon() {
        const path = [...this.#vertices];
        this.#clearShape();
        this.#complete('polygon', new google.maps.Polygon({ ...this.#finalOptions('polygon'), paths: path }));
    }

    #createVertexDot(latLng, isFirst) {
        const color = this.#shapeOptions.polygon?.strokeColor ?? '#3388ff';
        return new google.maps.Polyline({
            map: this.#map,
            path: [latLng, latLng],
            clickable: false,
            strokeOpacity: 0,
            zIndex: 1000,
            icons: [
                {
                    offset: '0',
                    icon: {
                        path: google.maps.SymbolPath.CIRCLE,
                        scale: isFirst ? 6 : 4,
                        fillColor: '#ffffff',
                        fillOpacity: 1,
                        strokeColor: color,
                        strokeOpacity: 1,
                        strokeWeight: 2,
                    },
                },
            ],
        });
    }

    // ─── Rectangle / circle ─────────────────────────────────────────────────────

    #boxDown(event) {
        const latLng = event?.latLng;
        if (!latLng) return;

        if (this.#anchor) {
            // A second press after a click finishes the shape where it is pressed.
            this.#updateBoxPreview(latLng);
            this.#finishBox();
            return;
        }

        this.#anchor = latLng;
        this.#pressPixel = this.#toPixel(latLng);
        this.#dragged = false;
        this.#updateBoxPreview(latLng);
    }

    #boxMove(event) {
        if (!this.#anchor || !event?.latLng) return;

        if (this.#pressPixel && !this.#dragged) {
            const pixel = this.#toPixel(event.latLng);
            this.#dragged = Boolean(pixel) && Math.hypot(pixel.x - this.#pressPixel.x, pixel.y - this.#pressPixel.y) > DRAG_DISTANCE_PX;
        }
        this.#updateBoxPreview(event.latLng);
    }

    #boxUp(event) {
        if (!this.#anchor) return;

        // A press and drag finishes on release; a plain click leaves the shape following the mouse until the next click.
        if (this.#pressPixel && this.#dragged && event?.latLng) {
            this.#updateBoxPreview(event.latLng);
            this.#finishBox();
            return;
        }
        this.#pressPixel = null;
    }

    #updateBoxPreview(latLng) {
        if (!this.#anchor) return;

        if (this.mode === 'rectangle') {
            const bounds = new google.maps.LatLngBounds(this.#anchor, this.#anchor);
            bounds.extend(latLng);
            if (!this.#preview) {
                this.#preview = new google.maps.Rectangle({ ...this.#previewOptions('rectangle'), map: this.#map });
            }
            this.#preview.setBounds(bounds);
            return;
        }

        const radius = google.maps.geometry?.spherical?.computeDistanceBetween?.(this.#anchor, latLng) ?? 0;
        if (!this.#preview) {
            this.#preview = new google.maps.Circle({ ...this.#previewOptions('circle'), map: this.#map, center: this.#anchor });
        }
        this.#preview.setRadius(radius);
    }

    #finishBox() {
        const type = this.mode;
        const preview = this.#preview;
        if (!preview) {
            this.#clearShape();
            return;
        }

        let overlay;
        if (type === 'rectangle') {
            const bounds = preview.getBounds();
            if (!bounds || bounds.getNorthEast().equals(bounds.getSouthWest())) {
                this.#clearShape();
                return;
            }
            overlay = new google.maps.Rectangle({ ...this.#finalOptions('rectangle'), bounds });
        } else {
            const radius = preview.getRadius();
            if (!(radius > 0)) {
                this.#clearShape();
                return;
            }
            overlay = new google.maps.Circle({ ...this.#finalOptions('circle'), center: preview.getCenter(), radius });
        }

        this.#clearShape();
        this.#complete(type, overlay);
    }

    // ─── Shared ─────────────────────────────────────────────────────────────────

    #complete(type, overlay) {
        overlay.setMap(this.#map);
        this.disable();
        this.#onComplete?.({ type, overlay });
    }

    #previewOptions(type) {
        return { ...(this.#shapeOptions[type] ?? {}), clickable: false, editable: false, draggable: false };
    }

    #finalOptions(type) {
        return { ...(this.#shapeOptions[type] ?? {}) };
    }

    #toPixel(latLng) {
        return this.#projector?.getProjection?.()?.fromLatLngToContainerPixel(latLng) ?? null;
    }

    #pixelDistance(a, b) {
        const pa = this.#toPixel(a);
        const pb = this.#toPixel(b);
        if (!pa || !pb) return Infinity;
        return Math.hypot(pa.x - pb.x, pa.y - pb.y);
    }
}
