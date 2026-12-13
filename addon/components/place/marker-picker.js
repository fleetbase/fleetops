import Component from '@glimmer/component';
import { action } from '@ember/object';
import { MARKER_GLYPHS, MARKER_SHAPES, placeMarkerStyle, placeMarkerUrl } from '../../utils/place-marker-svg';

/** The colours offered for a marker; the first is the default. */
export const MARKER_COLORS = ['#2563eb', '#0ea5e9', '#14b8a6', '#16a34a', '#f59e0b', '#f97316', '#e11d48', '#a855f7', '#475569'];

/**
 * `Place::MarkerPicker` — how a place shows on the map when it has no avatar of its own: the tile
 * or the badge, a glyph, and a colour. Stored on the place as `meta.marker`; the place saves it.
 *
 * @argument {Model} place
 * @argument {Boolean} disabled
 */
export default class PlaceMarkerPickerComponent extends Component {
    get style() {
        return placeMarkerStyle(this.args.place);
    }

    get shapes() {
        return Object.keys(MARKER_SHAPES).map((shape) => ({ shape, url: placeMarkerUrl({ ...this.style, shape }), isSelected: shape === this.style.shape }));
    }

    get glyphs() {
        return Object.keys(MARKER_GLYPHS).map((glyph) => ({ glyph, url: placeMarkerUrl({ ...this.style, glyph }), isSelected: glyph === this.style.glyph }));
    }

    get colors() {
        return MARKER_COLORS.map((color) => ({ color, isSelected: color === this.style.color }));
    }

    @action choose(key, value) {
        const place = this.args.place;
        const meta = place.meta && typeof place.meta === 'object' ? place.meta : {};
        const marker = { ...this.style, ...(meta.marker ?? {}), [key]: value };
        place.set('meta', { ...meta, marker });
    }
}
