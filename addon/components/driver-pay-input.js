import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * A number input with a prefix or suffix, matching MoneyInput. Calls `@onInput`
 * with the input event, the same as a plain `{{on "input"}}` handler.
 */
export default class DriverPayInputComponent extends Component {
    @action changed(event) {
        if (typeof this.args.onInput === 'function') this.args.onInput(event);
    }
}
