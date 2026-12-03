import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { STATUS_GLYPHS, statusKey } from '../../utils/vehicle-papers';

/**
 * A paper's status as a glyph and a word on its colour: Valid, Ends soon, Ended,
 * Missing (dashed), No end date, Not needed (muted, no fill), Replaced.
 * `@text` replaces the word, for "Valid to 3 Mar 2027" or "Ended 28 Nov 2026".
 */
export default class VehiclePapersStatusBadgeComponent extends Component {
    @service intl;

    get status() {
        return this.args.status ?? 'no_expiry';
    }

    get glyph() {
        return STATUS_GLYPHS[this.status] ?? 'minus';
    }

    get text() {
        return this.args.text ?? this.intl.t(statusKey(this.status));
    }
}
