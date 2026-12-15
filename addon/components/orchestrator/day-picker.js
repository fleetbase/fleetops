import Component from '@glimmer/component';
import { action } from '@ember/object';
import { format as formatDate } from 'date-fns';

/**
 * `Orchestrator::DayPicker` — the day the Orchestrator plans (Y-m-d `@day`), shown
 * as `@dayLabel`: ‹ and › step it (`@onShiftDay(-1 | 1)`), the label opens the
 * calendar and a picked day goes to `@onSetDay(day)`; Today returns to it.
 */
export default class OrchestratorDayPickerComponent extends Component {
    get today() {
        return formatDate(new Date(), 'yyyy-MM-dd');
    }

    get isToday() {
        return this.args.day === this.today;
    }

    /** The input covers the label; open the browser's calendar on a click anywhere on it. */
    @action openPicker(event) {
        event.target?.showPicker?.();
    }

    @action pick(event) {
        const day = event.target?.value;
        if (day && typeof this.args.onSetDay === 'function') {
            this.args.onSetDay(day);
        }
    }

    @action goToday() {
        if (typeof this.args.onSetDay === 'function') {
            this.args.onSetDay(this.today);
        }
    }
}
