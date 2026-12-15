import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { next } from '@ember/runloop';
import { format as formatDate } from 'date-fns';
import { dayFrom } from '../../utils/reschedule-orders';

function dayDate(day) {
    const date = new Date(`${day}T12:00:00`);
    return Number.isNaN(date.getTime()) ? null : date;
}

/**
 * `Orchestrator::RescheduleForm` — move orders to another day: the day (Today, Tomorrow, the
 * next Monday or any on the calendar) and the time, each order's own or one for all. Time
 * windows move with their orders (see utils/reschedule-orders).
 *
 * A popover (title, Cancel and Reschedule) unless `@embedded`, where it is the body of a
 * modal whose own buttons apply it, and each change goes to `@onChange(choice)`.
 *
 * @arg count      - How many orders move
 * @arg day        - The day it starts on (Y-m-d); tomorrow when none
 * @arg title      - The popover's title; "Reschedule N orders" when none
 * @arg hint       - A line under the title
 * @arg isRunning  - Rescheduling now
 * @arg embedded
 * @arg onApply({ day, time }) / onCancel() / onChange({ day, time })
 */
export default class OrchestratorRescheduleFormComponent extends Component {
    @service intl;

    @tracked day = this.args.day || dayFrom(1);
    @tracked setsTime = false;
    @tracked time = '09:00';

    constructor() {
        super(...arguments);
        // The modal's Reschedule button learns the first choice once this has rendered.
        next(this, this.changed);
    }

    get choice() {
        return { day: this.day, time: this.setsTime && this.time ? this.time : null };
    }

    get title() {
        return this.args.title ?? this.intl.t('orchestrator.reschedule.title', { count: this.args.count ?? 0 });
    }

    /** Today, Tomorrow and next Monday (or the Monday after, when tomorrow is one). */
    get quickDays() {
        const today = new Date();
        const toMonday = ((8 - today.getDay()) % 7 || 7) + (today.getDay() === 0 ? 7 : 0);
        return [
            { day: dayFrom(0), label: this.intl.t('orchestrator.reschedule.today') },
            { day: dayFrom(1), label: this.intl.t('orchestrator.reschedule.tomorrow') },
            { day: dayFrom(toMonday), label: formatDate(dayDate(dayFrom(toMonday)), 'EEE d MMM') },
        ].map((option) => ({ ...option, pressed: option.day === this.day }));
    }

    get dayLabel() {
        const date = dayDate(this.day);
        return date ? formatDate(date, 'EEEE d MMMM') : '';
    }

    get summary() {
        return this.setsTime
            ? this.intl.t('orchestrator.reschedule.summary-time', { day: this.dayLabel, time: this.time })
            : this.intl.t('orchestrator.reschedule.summary-keep', { day: this.dayLabel });
    }

    get canApply() {
        return Boolean(this.day && dayDate(this.day) && (!this.setsTime || /^\d{2}:\d{2}/.test(this.time ?? '')) && (this.args.count ?? 0) > 0 && !this.args.isRunning);
    }

    changed() {
        if (this.isDestroying || this.isDestroyed) return;
        if (typeof this.args.onChange === 'function') {
            this.args.onChange(this.canApply ? this.choice : null);
        }
    }

    @action pickDay(day) {
        this.day = day;
        this.changed();
    }

    @action inputDay(event) {
        if (event.target.value) this.pickDay(event.target.value);
    }

    @action openPicker(event) {
        try {
            event.target?.showPicker?.();
        } catch {
            // The browser opens its own on the click.
        }
    }

    @action setTimeMode(setsTime) {
        this.setsTime = setsTime;
        this.changed();
    }

    @action inputTime(event) {
        this.time = event.target.value;
        this.changed();
    }

    @action apply() {
        if (this.canApply) this.args.onApply?.(this.choice);
    }

    @action keydown(event) {
        if (event.key === 'Escape' && !this.args.embedded) {
            event.stopPropagation();
            this.args.onCancel?.();
        }
    }
}
