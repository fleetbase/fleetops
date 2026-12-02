import Component from '@glimmer/component';

/**
 * A MoneyInput for the driver pay pages. Takes the amount (minor units) once, when it
 * appears, and reports every change through `@onChange`, like Storefront's money fields.
 */
export default class DriverPayMoneyComponent extends Component {
    start = Number(this.args.value) || 0;
}
