import { MARKER_SHAPES, placeMarkerStyle, placeMarkerUrl } from './place-marker-svg';

/** The marker image a place without an avatar of its own once used; kept for callers that link it. */
export const PLACE_MARKER_URL = '/engines-dist/images/place-marker.svg';

/** How big a marker draws at scale 1, against its SVG's own size. */
const MARKER_SCALE = 0.78;

/**
 * Whether a place's avatar is the server's stock building, which every place without
 * an avatar of its own is given (`static/place-icons/basic-building.png`).
 *
 * @param {String|null} url
 * @returns {Boolean}
 */
export function isDefaultPlaceAvatar(url) {
    return !url || /\/place-icons\/basic-building\.png(\?|$)/.test(url);
}

/**
 * Icon options for a place's marker: its own avatar at `size`, or its standard marker (a tile or
 * a badge with a glyph, see `place-marker-svg`), anchored at its point so it marks the spot. Usable as Leaflet icon options and by the Google
 * adapter, whose advanced markers anchor at the bottom centre already.
 *
 * @param {Object} place
 * @param {Object} [options]
 * @param {Number} [options.size=16] An avatar's width and height
 * @param {Number} [options.scale=1] The pin's scale
 * @returns {{iconUrl: String, iconSize: Number[], iconAnchor?: Number[], popupAnchor?: Number[]}}
 */
export default function placeMarkerIcon(place, { size = 16, scale = 1 } = {}) {
    const url = place?.avatar_url;
    if (!isDefaultPlaceAvatar(url)) {
        return { iconUrl: url, iconSize: [size, size] };
    }

    const style = placeMarkerStyle(place);
    const shape = MARKER_SHAPES[style.shape];
    const [width, height] = [shape.width, shape.height].map((n) => Math.round(n * MARKER_SCALE * scale));
    return {
        iconUrl: placeMarkerUrl(style),
        iconSize: [width, height],
        iconAnchor: [Math.round(width / 2), height],
        popupAnchor: [0, -height],
        tooltipAnchor: [0, -Math.round(height * 0.6)],
    };
}
