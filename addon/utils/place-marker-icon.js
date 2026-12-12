/** The pin a place shows on the map when it has no avatar of its own. */
export const PLACE_MARKER_URL = '/engines-dist/images/place-marker.svg';

/** The pin's drawn size at scale 1: a 28×36 teardrop, its point at the bottom centre. */
const PIN = [22, 28];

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
 * Icon options for a place's marker: its own avatar at `size`, or the place pin, anchored
 * at its point so it marks the spot. Usable as Leaflet icon options and by the Google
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

    const [width, height] = PIN.map((n) => Math.round(n * scale));
    return {
        iconUrl: PLACE_MARKER_URL,
        iconSize: [width, height],
        iconAnchor: [Math.round(width / 2), height],
        popupAnchor: [0, -height],
        tooltipAnchor: [0, -Math.round(height * 0.6)],
    };
}
