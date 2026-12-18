/** Between the marker and its card or label, in px. */
export const MARKER_GAP = 10;

/** How near the arrow may come to a card's rounded corner. */
const ARROW_INSET = 18;

const clamp = (value, min, max) => Math.max(min, Math.min(value, Math.max(min, max)));

/**
 * The box a marker's picture covers, from the point it marks.
 *
 * @param {{x: Number, y: Number}} point In px from the map's top left
 * @param {Number[]} size
 * @param {Number[]} [anchor] The picture's own point that sits on the marked one; its centre by default
 */
export function markerBoxAt(point, size = [20, 20], anchor = null) {
    const [width, height] = size;
    const [ax, ay] = anchor ?? [width / 2, height / 2];
    const left = point.x - ax;
    const top = point.y - ay;

    return { left, top, right: left + width, bottom: top + height, x: left + width / 2, y: top + height / 2 };
}

/**
 * Where a card goes for a marker: above it, below when the top is in the way, beside it when
 * neither fits. It never leaves `area`; the arrow stays on the marker.
 *
 * @param {Object} box From `markerBoxAt`
 * @param {{width: Number, height: Number}} size The card's
 * @param {{left: Number, top: Number, right: Number, bottom: Number}} area
 * @returns {{side: String, left: Number, top: Number, arrow: Number}} `arrow` runs along the card's edge
 */
export function placeMarkerCard(box, { width, height }, area) {
    const fitsAbove = box.top - MARKER_GAP - height >= area.top;
    const fitsBelow = box.bottom + MARKER_GAP + height <= area.bottom;

    if (fitsAbove || fitsBelow) {
        const left = clamp(box.x - width / 2, area.left, area.right - width);
        return {
            side: fitsAbove ? 'above' : 'below',
            left,
            top: fitsAbove ? box.top - MARKER_GAP - height : box.bottom + MARKER_GAP,
            arrow: clamp(box.x - left, ARROW_INSET, width - ARROW_INSET),
        };
    }

    const fitsRight = box.right + MARKER_GAP + width <= area.right;
    const top = clamp(box.y - height / 2, area.top, area.bottom - height);
    return {
        side: fitsRight ? 'right' : 'left',
        left: fitsRight ? box.right + MARKER_GAP : Math.max(area.left, box.left - MARKER_GAP - width),
        top,
        arrow: clamp(box.y - top, ARROW_INSET, height - ARROW_INSET),
    };
}

/** How far the marker must move sideways for a card centred on it to lie inside `stretch`, in px. */
export function shiftIntoView(x, width, stretch, margin = 8) {
    if (!stretch || stretch.right - stretch.left < width) {
        return 0;
    }

    return clamp(x, stretch.left + width / 2 + margin, stretch.right - width / 2 - margin) - x;
}
