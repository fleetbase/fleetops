/**
 * The two standard place markers, drawn as SVG: a rounded tile with a pointer (the default) and a
 * round badge with a short tail. Either carries one of a few glyphs, in white on a colour.
 */

export const DEFAULT_MARKER_COLOR = '#2563eb';

/** A marker's shapes: its viewBox size, the point it marks, and where its glyph sits. */
export const MARKER_SHAPES = {
    tile: { width: 30, height: 38, tip: [15, 33], centre: [15, 15] },
    badge: { width: 32, height: 38, tip: [16, 34], centre: [16, 15] },
};

/** The glyphs, drawn around (0, 0) at about 12px; `{c}` is the marker's colour. */
export const MARKER_GLYPHS = {
    building:
        '<rect x="-4.5" y="-5.7" width="9" height="11.4" rx="1.2" fill="#fff"/><g fill="{c}"><rect x="-2.9" y="-3.9" width="2" height="2" rx=".4"/><rect x=".9" y="-3.9" width="2" height="2" rx=".4"/><rect x="-2.9" y="-.7" width="2" height="2" rx=".4"/><rect x=".9" y="-.7" width="2" height="2" rx=".4"/><rect x="-1.1" y="2.5" width="2.2" height="3.2" rx=".4"/></g>',
    warehouse: '<path d="M-6 -1.5L0 -6l6 4.5V5.5h-12z" fill="#fff"/><rect x="-3" y="0" width="6" height="5.5" fill="{c}"/><path d="M-3 2h6M-3 3.8h6" stroke="#fff" stroke-width=".8"/>',
    store: '<path d="M-5.5 -5h11l1 3.2a2.2 2.2 0 0 1-4.4 0a2.2 2.2 0 0 1-4.2 0a2.2 2.2 0 0 1-4.4 0z" fill="#fff"/><rect x="-4.6" y="-.4" width="9.2" height="6" fill="#fff"/><rect x="-1.4" y="1.6" width="2.8" height="4" fill="{c}"/>',
    home: '<path d="M-6 -.5L0 -6l6 5.5V5.5h-12z" fill="#fff"/><rect x="-1.4" y="1.5" width="2.8" height="4" fill="{c}"/>',
    flag: '<path d="M-3.5 -6v12" stroke="#fff" stroke-width="1.6" stroke-linecap="round"/><path d="M-3 -5.5h7.5l-2 2.6 2 2.6H-3z" fill="#fff"/>',
    dot: '<circle r="4.2" fill="#fff"/>',
};

/** A place type that reads as one of the glyphs. */
const TYPE_GLYPHS = [
    [/warehouse|depot|hub|dock|yard/i, 'warehouse'],
    [/store|shop|retail|restaurant|market/i, 'store'],
    [/home|house|residen|apartment/i, 'home'],
];

const HEX = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i;

/** The shape, glyph and colour a place's marker uses: its own choice (meta.marker), else the defaults. */
export function placeMarkerStyle(place) {
    const own = place?.meta?.marker ?? {};
    const byType = TYPE_GLYPHS.find(([pattern]) => pattern.test(place?.type ?? ''))?.[1];
    return {
        shape: MARKER_SHAPES[own.shape] ? own.shape : 'tile',
        glyph: MARKER_GLYPHS[own.glyph] ? own.glyph : (byType ?? 'building'),
        color: HEX.test(own.color ?? '') ? own.color : DEFAULT_MARKER_COLOR,
    };
}

/** Darker by `amount` (0–1), for the gradient's lower stop. */
function shade(hex, amount) {
    const full = hex.length === 4 ? `#${[...hex.slice(1)].map((ch) => ch + ch).join('')}` : hex;
    const channels = [1, 3, 5].map((i) => Math.round(parseInt(full.slice(i, i + 2), 16) * (1 - amount)));
    return `#${channels.map((n) => n.toString(16).padStart(2, '0')).join('')}`;
}

/** The marker's SVG markup. */
export function placeMarkerSvg({ shape = 'tile', glyph = 'building', color = DEFAULT_MARKER_COLOR } = {}) {
    const { width, height, tip, centre } = MARKER_SHAPES[shape] ?? MARKER_SHAPES.tile;
    const deep = shade(color, 0.22);
    const body =
        shape === 'badge'
            ? `<path d="M12.4 27.6L16 33.4l3.6-5.8z" fill="#fff"/><circle cx="16" cy="15" r="13" fill="#fff"/><circle cx="16" cy="15" r="11" fill="url(#g)"/>`
            : `<path d="M11.2 26L15 32.6 18.8 26z" fill="#fff"/><rect x="2" y="2" width="26" height="26" rx="8" fill="#fff"/><rect x="4" y="4" width="22" height="22" rx="6.5" fill="url(#g)"/>`;
    const mark = (MARKER_GLYPHS[glyph] ?? MARKER_GLYPHS.building).replace(/\{c\}/g, deep);
    return (
        `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">` +
        `<defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${color}"/><stop offset="1" stop-color="${deep}"/></linearGradient>` +
        `<filter id="l" x="-30%" y="-20%" width="160%" height="150%"><feDropShadow dx="0" dy="1" stdDeviation="1" flood-color="#0f172a" flood-opacity=".35"/></filter></defs>` +
        `<ellipse cx="${tip[0]}" cy="${tip[1] - 0.2}" rx="3.2" ry="1.1" fill="#0f172a" opacity=".28"/>` +
        `<g filter="url(#l)">${body}</g>` +
        `<g transform="translate(${centre[0]} ${centre[1]}) scale(.95)">${mark}</g></svg>`
    );
}

const cache = new Map();

/** The marker as a data URL, cached by style, so every place with the same style shares one image. */
export function placeMarkerUrl(style) {
    const key = `${style.shape}|${style.glyph}|${style.color}`;
    if (!cache.has(key)) {
        cache.set(key, `data:image/svg+xml;charset=utf-8,${encodeURIComponent(placeMarkerSvg(style))}`);
    }
    return cache.get(key);
}
