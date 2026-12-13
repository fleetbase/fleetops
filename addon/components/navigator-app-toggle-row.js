import Component from '@glimmer/component';
import { guidFor } from '@ember/object/internals';

/**
 * One switch in a settings section: a Settings::Row with the label (and its tooltip) and the
 * switch on the right. Anything passed as a block (sub-options) sits under the row, indented,
 * and only when given, so a caller shows it while the switch is on.
 *
 * @argument {String} label
 * @argument {String} sub optional short line under the label
 * @argument {String} description what the switch does, in the label's tooltip
 * @argument {Boolean} isToggled
 * @argument {Function} onToggle receives the new value
 * @argument {Boolean} disabled
 * @argument {String} badge optional short tag after the label, e.g. NEW
 */
export default class NavigatorAppToggleRowComponent extends Component {
    id = guidFor(this);

    get labelId() {
        return `${this.id}-label`;
    }
}
