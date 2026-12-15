import Component from '@glimmer/component';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { addDays, format as formatDate } from 'date-fns';

/** A Y-m-d day as a local date (noon, so a DST change never moves it a day). */
function dayDate(day) {
    const date = day ? new Date(`${day}T12:00:00`) : new Date();
    return Number.isNaN(date.getTime()) ? new Date() : date;
}

/**
 * `Orchestrator::DayPicker` — a day (Y-m-d `@day`, today when none) as ‹ day ›: ‹ and ›
 * step it, the label opens the calendar, Today returns to it. A picked or stepped day goes
 * to `@onSetDay(day)`; `@onShiftDay(-1 | 1)`, when given, takes the steps instead.
 *
 * `@dayLabel` and `@dayRelative` override the label ("Mon 14 Dec") and its note (Today,
 * Tomorrow, Yesterday); `@pickLabel` is the calendar's title. Used by the Orchestrator's
 * pool and Scope › Routes.
 */
export default class OrchestratorDayPickerComponent extends Component {
    @service intl;

    get today() {
        return formatDate(new Date(), 'yyyy-MM-dd');
    }

    get day() {
        return this.args.day || this.today;
    }

    get isToday() {
        return this.day === this.today;
    }

    get label() {
        return this.args.dayLabel ?? formatDate(dayDate(this.day), 'EEE d MMM');
    }

    get relative() {
        if (this.args.dayRelative !== undefined) return this.args.dayRelative;
        const offset = Math.round((dayDate(this.day) - dayDate(this.today)) / 86400000);
        if (offset === 0) return this.intl.t('orchestrator.canvas.today');
        if (offset === 1) return this.intl.t('orchestrator.canvas.tomorrow');
        if (offset === -1) return this.intl.t('orchestrator.canvas.yesterday');
        return null;
    }

    get pickLabel() {
        return this.args.pickLabel ?? this.intl.t('orchestrator.canvas.pick-day');
    }

    @action shift(days) {
        if (typeof this.args.onShiftDay === 'function') {
            return this.args.onShiftDay(days);
        }
        this.emit(formatDate(addDays(dayDate(this.day), days), 'yyyy-MM-dd'));
    }

    /** The input covers the label; open the browser's calendar on a click anywhere on it. */
    @action openPicker(event) {
        try {
            event.target?.showPicker?.();
        } catch {
            // Not allowed here (no user gesture): the browser opens its own on the click.
        }
    }

    @action pick(event) {
        const day = event.target?.value;
        if (day) this.emit(day);
    }

    @action goToday() {
        this.emit(this.today);
    }

    emit(day) {
        if (day && typeof this.args.onSetDay === 'function') {
            this.args.onSetDay(day);
        }
    }
}
