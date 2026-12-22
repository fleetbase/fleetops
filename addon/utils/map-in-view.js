/**
 * Where on the map behind the windows a record can be shown, and how to bring it there.
 *
 * The canvas draws its pages as windows over one live map. A record located from a window
 * belongs on that map, in the part of it the windows leave in view, not in a modal.
 */

/** The narrowest stretch of map worth showing a record in, in px. */
export const MIN_VISIBLE_WIDTH = 280;

const TILE_SIZE = 256;
const MAX_LATITUDE = 85.0511287798;

/**
 * The widest stretch of `area` that no obstacle covers across its middle row: the
 * windows, sheets and controls drawn over the map. Obstacles that do not reach that row
 * (a short control column at the bottom) leave it in view.
 *
 * @param {{left: Number, right: Number, top: Number, bottom: Number}} area The map's part of the viewport
 * @param {Array<{left: Number, right: Number, top: Number, bottom: Number}>} obstacles
 * @param {Number} [minWidth]
 * @returns {{left: Number, right: Number, x: Number, y: Number}|null} Its edges and its centre, or null when too narrow
 */
export function visibleMapStretch(area, obstacles = [], minWidth = MIN_VISIBLE_WIDTH) {
    const y = (area.top + area.bottom) / 2;
    const covered = obstacles
        .filter((rect) => rect.top <= y && rect.bottom >= y && rect.right > area.left && rect.left < area.right)
        .map((rect) => [Math.max(rect.left, area.left), Math.min(rect.right, area.right)])
        .sort((a, b) => a[0] - b[0]);

    let best = null;
    let from = area.left;
    const consider = (left, right) => {
        if (right - left >= minWidth && (!best || right - left > best.right - best.left)) {
            best = { left, right, x: (left + right) / 2, y };
        }
    };
    for (const [left, right] of covered) {
        consider(from, left);
        from = Math.max(from, right);
    }
    consider(from, area.right);

    return best;
}

function project({ lat, lng }, zoom) {
    const size = TILE_SIZE * 2 ** zoom;
    const sin = Math.sin((Math.max(-MAX_LATITUDE, Math.min(MAX_LATITUDE, lat)) * Math.PI) / 180);
    return {
        x: ((lng + 180) / 360) * size,
        y: (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * size,
    };
}

function unproject({ x, y }, zoom) {
    const size = TILE_SIZE * 2 ** zoom;
    const n = Math.PI - (2 * Math.PI * y) / size;
    return {
        lat: (180 / Math.PI) * Math.atan(Math.sinh(n)),
        lng: (x / size) * 360 - 180,
    };
}

/**
 * The centre that puts `point` `dx`, `dy` px from the map's centre at `zoom` (Web Mercator,
 * as Google Maps and Leaflet both draw): one move brings the record where it is in view.
 *
 * @param {{lat: Number, lng: Number}} point
 * @param {Number} zoom
 * @param {Number} dx
 * @param {Number} dy
 * @returns {{lat: Number, lng: Number}}
 */
export function centerPlacing(point, zoom, dx, dy) {
    const { x, y } = project(point, zoom);
    return unproject({ x: x - dx, y: y - dy }, zoom);
}

/**
 * A record's point: its `location` (GeoJSON, lng first) or its `latitude` and `longitude`.
 *
 * @param {Object} record
 * @returns {{lat: Number, lng: Number}|null}
 */
export function pointOf(record) {
    const coordinates = record?.location?.coordinates;
    if (Array.isArray(coordinates) && coordinates.length >= 2) {
        const [lng, lat] = coordinates.map(Number);
        if (Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0)) {
            return { lat, lng };
        }
    }
    const lat = Number(record?.latitude);
    const lng = Number(record?.longitude);
    if (Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0) && record?.latitude != null && record?.longitude != null) {
        return { lat, lng };
    }
    return null;
}
