import Component from '@glimmer/component';
import { action } from '@ember/object';
import { PRIORITY_STEPS, priorityOf, priorityStep } from '../../../utils/order-priority';

/** How soon an order is planned beside the others: a scale from Lowest to Urgent. */
export default class OrderFormPriorityComponent extends Component {
    get value() {
        return priorityOf(this.args.resource.orchestrator_priority);
    }

    get step() {
        return priorityStep(this.value);
    }

    get steps() {
        return PRIORITY_STEPS.map((step) => ({ ...step, isOn: step === this.step }));
    }

    @action set(value) {
        this.args.resource.orchestrator_priority = value;
    }

    @action slide({ target }) {
        this.set(Number(target.value));
    }
}
