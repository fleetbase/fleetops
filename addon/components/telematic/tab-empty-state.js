import Component from '@glimmer/component';

const TONES = ['success', 'warning', 'danger', 'info'];

export default class TelematicTabEmptyStateComponent extends Component {
    /** The callout's tint: success, warning, danger or info; anything else is neutral. */
    get tone() {
        return TONES.includes(this.args.tone) ? this.args.tone : 'default';
    }
}
