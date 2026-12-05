import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { schedule } from '@ember/runloop';

const DAY = 24 * 60 * 60 * 1000;

/** How far ahead a schedule counts as due soon. */
export const DUE_SOON_DAYS = 14;

export const VIEWS = [
    { id: 'dayGridWeek', key: 'week' },
    { id: 'dayGridMonth', key: 'month' },
];

/** Whole days from `today` (midnight) to `date` (midnight): negative when past. */
export function daysFrom(date, today = new Date()) {
    const start = new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime();
    const target = new Date(date);
    const day = new Date(target.getFullYear(), target.getMonth(), target.getDate()).getTime();
    return Math.round((day - start) / DAY);
}

/**
 * The schedules that need a slot: overdue ones (past their next due date, or
 * marked overdue), most overdue first, and those due within `DUE_SOON_DAYS`,
 * soonest first. Paused schedules are left out.
 */
export function needsScheduling(schedules = [], today = new Date()) {
    const overdue = [];
    const dueSoon = [];

    for (const schedule of Array.from(schedules ?? [])) {
        if (!schedule || schedule.status === 'paused') continue;

        const due = schedule.next_due_date ? daysFrom(schedule.next_due_date, today) : null;
        if (schedule.status === 'overdue' || (due !== null && due < 0)) {
            overdue.push({ schedule, days: due === null ? 0 : -due });
        } else if (due !== null && due <= DUE_SOON_DAYS) {
            dueSoon.push({ schedule, days: due });
        }
    }

    overdue.sort((a, b) => b.days - a.days);
    dueSoon.sort((a, b) => a.days - b.days);
    return { overdue, dueSoon };
}

/**
 * `MaintenanceSchedule::CalendarBoard` — the maintenance calendar on the canvas
 * (H3): one card with a "Needs scheduling" rail (overdue, then due soon) beside
 * a week or month calendar driven by its own toolbar.
 *
 * @events is the FullCalendar event source; @schedules the loaded schedules for
 * the rail. @onEventClick opens an event, @onSelect a schedule from the rail,
 * @onCreate starts a new one.
 */
export default class MaintenanceScheduleCalendarBoardComponent extends Component {
    @service intl;

    @tracked title = '';
    @tracked view = this.initialView;

    /** The view the calendar starts in; not tracked, as the calendar reads it while rendering. */
    get initialView() {
        return this.args.initialView ?? 'dayGridWeek';
    }

    api = null;

    get views() {
        return VIEWS.map((view) => ({ ...view, label: this.intl.t(`maintenance-schedule.calendar.${view.key}`), selected: view.id === this.view }));
    }

    get rail() {
        const { overdue, dueSoon } = needsScheduling(this.args.schedules, this.args.today ?? new Date());
        return {
            count: overdue.length + dueSoon.length,
            overdue: overdue.map(({ schedule, days }) => this.#card(schedule, this.intl.t('maintenance-schedule.calendar.overdue-by', { count: days }))),
            dueSoon: dueSoon.map(({ schedule, days }) => this.#card(schedule, this.#dueIn(schedule, days))),
        };
    }

    #card(schedule, detail) {
        return {
            schedule,
            subject: schedule.subject_name || schedule.title || schedule.name || schedule.public_id,
            title: schedule.subject_name ? schedule.title || schedule.name : null,
            detail,
        };
    }

    #dueIn(schedule, days) {
        const when = days === 0 ? this.intl.t('maintenance-schedule.calendar.due-today') : this.intl.t('maintenance-schedule.calendar.due-in', { count: days });
        return schedule.next_due_odometer ? `${when} · ${this.intl.t('maintenance-schedule.calendar.at-odometer', { odometer: Number(schedule.next_due_odometer).toLocaleString() })}` : when;
    }

    @action setup(api) {
        this.api = api;
        api.on('datesSet', this.syncTitle);
        this.args.onInit?.(api);
    }

    /** FullCalendar reports its first range while it renders: take it once rendering is done. */
    @action syncTitle({ view }) {
        schedule('afterRender', this, () => {
            if (this.isDestroying || this.isDestroyed) return;
            this.title = view.title;
            this.view = view.type;
        });
    }

    @action today() {
        this.api?.today();
    }

    @action prev() {
        this.api?.prev();
    }

    @action next() {
        this.api?.next();
    }

    @action changeView(view) {
        this.view = view;
        this.api?.changeView(view);
    }

    @action select(schedule) {
        this.args.onSelect?.(schedule);
    }
}
