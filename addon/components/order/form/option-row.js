import Component from '@glimmer/component';
import { action } from '@ember/object';
import { guidFor } from '@ember/object/internals';

/**
 * Something an order can ask for: a switch that says what it does, its own options under it while
 * it is on. `@title`, `@hint`, `@icon`, `@isOn`, `@onToggle(isOn)`, `@disabled`.
 */
export default class OrderFormOptionRowComponent extends Component {
    titleId = `${guidFor(this)}-title`;
    hintId = `${guidFor(this)}-hint`;

    @action toggle() {
        this.args.onToggle(!this.args.isOn);
    }
}
