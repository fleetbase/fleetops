import Component from '@glimmer/component';
import { guidFor } from '@ember/object/internals';

/**
 * One setting on the Navigator app settings page: the switch, its label and a line saying
 * what it does, edge to edge in the panel with a border below. Anything passed as a block
 * (sub-options) sits under the description, lined up with the label.
 *
 * @argument {String} label
 * @argument {String} description
 * @argument {Boolean} isToggled
 * @argument {Function} onToggle receives the new value
 * @argument {Boolean} disabled
 * @argument {String} badge optional short tag after the label, e.g. NEW
 */
export default class NavigatorAppSettingsToggleRowComponent extends Component {
    id = guidFor(this);

    get labelId() {
        return `${this.id}-label`;
    }

    get descriptionId() {
        return `${this.id}-description`;
    }
}
