/**
 * Places the captions beside a route's markers: on the right, else the left, above or below,
 * wherever one covers neither a marker nor another caption nor a window. One that fits nowhere
 * is left out until the map is zoomed. The markers' HTML carries them (`waypointIconHtml`).
 */
export const CAPTION_SIDES = ['right', 'left', 'top', 'bottom'];
const GAP = 6;

const overlaps = (a, b) => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;

/** The box a caption of `width` × `height` takes on a side of its marker. */
export function captionBox(marker, { width, height }, side) {
    const x = (marker.left + marker.right) / 2;
    const y = (marker.top + marker.bottom) / 2;
    const at = {
        right: [marker.right + GAP, y - height / 2],
        left: [marker.left - GAP - width, y - height / 2],
        top: [x - width / 2, marker.top - GAP - height],
        bottom: [x - width / 2, marker.bottom + GAP],
    }[side];
    return { left: at[0], top: at[1], right: at[0] + width, bottom: at[1] + height };
}

/**
 * @param {Array<{ marker: Object, size: { width: Number, height: Number } }>} captions
 * @param {Object[]} obstacles Boxes no caption may cover
 * @returns {Array<String|null>} A side for each caption, null for one that fits nowhere
 */
export function captionSides(captions, obstacles = []) {
    const taken = [...obstacles, ...captions.map(({ marker }) => marker)];
    return captions.map(({ marker, size }) => {
        for (const side of CAPTION_SIDES) {
            const box = captionBox(marker, size, side);
            if (!taken.some((other) => other !== marker && overlaps(box, other))) {
                taken.push(box);
                return side;
            }
        }
        return null;
    });
}

let later = null;
let lastObstacles = null;

/** Lays out every caption on the page, now and once more when what is moving has settled. */
export default function layoutMarkerCaptions(obstacleSelector = null) {
    lastObstacles = obstacleSelector;
    layOut(obstacleSelector);
    captionAdded();
}

/** A caption has come onto the map after the others were laid out. */
export function captionAdded() {
    clearTimeout(later);
    later = setTimeout(() => layOut(lastObstacles), 60);
}

function layOut(obstacleSelector) {
    const elements = [...document.querySelectorAll('[data-marker-caption]')];
    if (!elements.length) {
        return;
    }
    const obstacles = obstacleSelector
        ? [...document.querySelectorAll(obstacleSelector)].map((element) => element.getBoundingClientRect()).filter(({ width, height }) => width > 0 && height > 0)
        : [];
    const captions = elements.map((element) => ({
        marker: element.previousElementSibling.getBoundingClientRect(),
        size: { width: element.offsetWidth, height: element.offsetHeight },
    }));
    captionSides(captions, obstacles).forEach((side, index) => {
        if (side) {
            elements[index].dataset.side = side;
        } else {
            delete elements[index].dataset.side;
        }
    });
}
