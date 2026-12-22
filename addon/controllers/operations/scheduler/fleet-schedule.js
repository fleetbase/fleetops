import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, computed } from '@ember/object';
import { task } from 'ember-concurrency';
import { format, startOfWeek, endOfWeek, addWeeks, addDays, formatISO, startOfDay, isSameDay, isSameMonth, differenceInMinutes, isValid } from 'date-fns';
import { Tooltip } from '@fleetbase/ember-ui/utils/floating';
import initialsOf from '../../../utils/initials-of';
import { fromWallClock, toWallClock, userTimezone } from '@fleetbase/ember-ui/utils/zoned-time';

/** How many weeks one load covers, from its first week. */
const LOADED_WEEKS = 5;

const asDate = (value) => {
    const date = value instanceof Date ? value : new Date(value);
    return isValid(date) ? date : null;
};

/** A shift's tone on the canvas grid, by when it starts: morning, late or night. */
export function shiftTone(start) {
    const hour = start.getHours();
    return hour >= 5 && hour < 12 ? 'is-morning' : hour >= 12 && hour < 19 ? 'is-late' : 'is-night';
}

/** This week's Monday, on a clock in `timezone`. */
function thisWeekIn(timezone) {
    return startOfWeek(toWallClock(new Date(), timezone), { weekStartsOn: 1 });
}

/** Whether [start, end) overlaps the day starting at `day`. */
function overlapsDay(start, end, day) {
    const next = addDays(day, 1);
    return start < next && (end ?? start) > day;
}

/**
 * OperationsSchedulerFleetScheduleController
 *
 * Fleet-wide driver schedule calendar using FullCalendar `resourceTimelineWeek` view.
 * Each driver is a resource row; materialised ScheduleItem records are rendered as
 * events; approved ScheduleExceptions are shown as red background blocks.
 *
 * Data flow:
 *   1. Route loads active drivers and passes them to this controller
 *   2. loadScheduleItems task fetches materialised shifts for the current window
 *   3. loadScheduleExceptions task fetches approved time-off blocks
 *   4. events / calendarResources computed properties transform data for FullCalendar
 */
export default class OperationsSchedulerFleetScheduleController extends Controller {
    @service formSheet;
    @service modalsManager;
    @service notifications;
    @service store;
    @service fetch;
    @service intl;

    @tracked drivers = [];
    @tracked scheduleItems = [];
    @tracked exceptions = [];
    @tracked calendarApi = null;
    @service canvasShell;
    @service currentUser;

    /**
     * The canvas grid's week (its Monday), and the first week of what is loaded:
     * wall-clock Dates on the user's clock, like every date the grid works with.
     */
    @tracked weekStart = thisWeekIn(userTimezone(this.currentUser));
    @tracked loadedFrom = thisWeekIn(userTimezone(this.currentUser));
    /** The shift being dragged to another cell. */
    #draggedItem = null;

    // ── Time zone ─────────────────────────────────────────────────────────────

    /**
     * The zone the schedule is shown in: the one the user picked (account
     * menu), else their profile's, else the browser's. The grid works in
     * wall-clock Dates on that clock (`toWallClock`) and turns them back into
     * instants (`fromWallClock`) only to load and save.
     */
    get timezone() {
        return userTimezone(this.currentUser);
    }

    /** Now on the user's clock. */
    #now() {
        return toWallClock(new Date(), this.timezone);
    }

    /** An instant from the API, on the user's clock. */
    #onClock(value) {
        const date = asDate(value);
        return date && toWallClock(date, this.timezone);
    }

    // ── Calendar window ───────────────────────────────────────────────────────

    get windowStart() {
        return formatISO(fromWallClock(this.loadedFrom, this.timezone));
    }

    get windowEnd() {
        return formatISO(fromWallClock(addWeeks(endOfWeek(this.loadedFrom, { weekStartsOn: 1 }), LOADED_WEEKS - 1), this.timezone));
    }

    // ── Canvas week grid (R2) ────────────────────────────────────────────────

    get isCanvas() {
        return Boolean(this.canvasShell?.isCanvas);
    }

    /** The week's seven days: `{ date, key, weekday, label, isToday }`. */
    get days() {
        const today = this.#now();
        return Array.from({ length: 7 }, (_, i) => {
            const date = addDays(this.weekStart, i);
            return { date, key: format(date, 'yyyy-MM-dd'), weekday: format(date, 'EEE'), label: format(date, 'd'), isToday: isSameDay(date, today) };
        });
    }

    /** "May 4 – 10, 2026", or "Apr 27 – May 3, 2026" across months. */
    get weekLabel() {
        const last = addDays(this.weekStart, 6);
        return `${format(this.weekStart, 'MMM d')} – ${format(last, isSameMonth(this.weekStart, last) ? 'd' : 'MMM d')}, ${format(last, 'yyyy')}`;
    }

    get isThisWeek() {
        return isSameDay(this.weekStart, thisWeekIn(this.timezone));
    }

    /**
     * One row per driver: the week's hours and, per day, its shifts and time off.
     * Shifts are grouped by driver once, so the grid costs one pass over them.
     */
    get rows() {
        const byDriver = new Map();
        for (const item of this.scheduleItems) {
            const start = this.#onClock(item.start_at);
            if (!start || item.status === 'cancelled') continue;
            const end = this.#onClock(item.end_at) ?? start;
            const list = byDriver.get(item.assignee_uuid) ?? [];
            list.push({ item, start, end });
            byDriver.set(item.assignee_uuid, list);
        }
        const timeOff = new Map();
        for (const exception of this.exceptions) {
            if (exception.status !== 'approved') continue;
            const start = this.#onClock(exception.start_at);
            if (!start) continue;
            const list = timeOff.get(exception.subject_uuid) ?? [];
            list.push({ exception, start, end: this.#onClock(exception.end_at) ?? start });
            timeOff.set(exception.subject_uuid, list);
        }

        const days = this.days;
        return this.drivers.map((driver) => {
            const shifts = byDriver.get(driver.id) ?? [];
            const off = timeOff.get(driver.id) ?? [];
            let minutes = 0;
            const cells = days.map((day) => {
                const dayShifts = shifts
                    .filter(({ start }) => isSameDay(start, day.date))
                    .sort((a, b) => a.start - b.start)
                    .map(({ item, start, end }) => {
                        minutes += Math.max(0, differenceInMinutes(end, start));
                        return { item, label: `${format(start, 'HH:mm')}–${format(end, 'HH:mm')}`, title: item.title, tone: shiftTone(start), status: item.status };
                    });
                return { day, shifts: dayShifts, isOff: off.some(({ start, end }) => overlapsDay(start, end, day.date)) };
            });
            return { driver, initials: initialsOf(driver.name), cells, hours: Math.round((minutes / 60) * 10) / 10 };
        });
    }

    /** Drivers on shift each day of the week. */
    get coverage() {
        const rows = this.rows;
        return this.days.map((day, i) => ({ day, count: rows.filter((row) => row.cells[i].shifts.length > 0).length }));
    }

    #showWeek(weekStart) {
        this.weekStart = weekStart;
        const loadedUntil = addWeeks(this.loadedFrom, LOADED_WEEKS);
        if (weekStart < this.loadedFrom || weekStart >= loadedUntil) {
            this.loadedFrom = weekStart;
            this.loadScheduleItems.perform();
        }
    }

    @action showPreviousWeek() {
        this.#showWeek(addWeeks(this.weekStart, -1));
    }

    @action showNextWeek() {
        this.#showWeek(addWeeks(this.weekStart, 1));
    }

    @action showThisWeek() {
        this.#showWeek(thisWeekIn(this.timezone));
    }

    @action onShiftDragStart(item, event) {
        this.#draggedItem = item;
        event.dataTransfer.setData('text/plain', item.id);
        event.dataTransfer.effectAllowed = 'move';
    }

    @action onCellDragOver(event) {
        if (this.#draggedItem) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
    }

    /** A shift dropped on another cell moves there, same hours on the user's clock, that driver. */
    @action async onCellDrop(driver, day, event) {
        const item = this.#draggedItem;
        this.#draggedItem = null;
        if (!item) return;
        event.preventDefault();

        const start = this.#onClock(item.start_at);
        if (!start) return;
        const end = this.#onClock(item.end_at) ?? start;
        const shift = Math.round((day.date - startOfDay(start)) / 86400000);
        if (shift === 0 && item.assignee_uuid === driver.id) return;

        const previous = { start_at: item.start_at, end_at: item.end_at, assignee_uuid: item.assignee_uuid };
        const moved = (date) => fromWallClock(addDays(date, shift), this.timezone).toISOString();
        item.setProperties({ start_at: moved(start), end_at: moved(end), assignee_uuid: driver.id });
        this.scheduleItems = [...this.scheduleItems];
        try {
            await item.save();
            this.notifications.success(this.intl.t('scheduler.shift-updated'));
        } catch (error) {
            item.setProperties(previous);
            this.scheduleItems = [...this.scheduleItems];
            this.notifications.serverError(error);
        }
    }

    // ── FullCalendar data ─────────────────────────────────────────────────────

    /**
     * Transform drivers into FullCalendar resource objects.
     */
    @computed('drivers.[]')
    get calendarResources() {
        return this.drivers.map((driver) => ({
            id: driver.id,
            title: driver.name,
            extendedProps: { driver },
        }));
    }

    /**
     * Transform schedule items and approved exceptions into FullCalendar event objects.
     * Approved exceptions are rendered as red background blocks.
     */
    @computed('scheduleItems.[]', 'exceptions.[]', 'drivers.[]', 'timezone')
    get events() {
        const shiftEvents = this.scheduleItems.map((item) => {
            const driver = this.drivers.find((d) => d.id === item.assignee_uuid);
            return {
                id: item.id,
                resourceId: item.assignee_uuid,
                title: item.title || (driver ? `${driver.name} — Shift` : 'Shift'),
                start: this.#onClock(item.start_at),
                end: this.#onClock(item.end_at),
                backgroundColor: this.getShiftColor(item),
                borderColor: this.getShiftColor(item),
                extendedProps: { scheduleItem: item, driver },
            };
        });

        const exceptionEvents = this.exceptions
            .filter((e) => e.status === 'approved')
            .map((exception) => ({
                id: `exc-${exception.id}`,
                resourceId: exception.subject_uuid,
                start: this.#onClock(exception.start_at),
                end: this.#onClock(exception.end_at),
                display: 'background',
                backgroundColor: '#FCA5A5', // red-300
                extendedProps: { exception },
            }));

        return [...shiftEvents, ...exceptionEvents];
    }

    /**
     * Map shift status to a color for the calendar event.
     */
    getShiftColor(item) {
        const colors = {
            scheduled: '#6366f1', // indigo
            confirmed: '#22c55e', // green
            in_progress: '#3b82f6', // blue
            completed: '#9ca3af', // gray
            cancelled: '#ef4444', // red
            no_show: '#f97316', // orange
        };
        return colors[item.status] || '#6366f1';
    }

    // ── Data loading ──────────────────────────────────────────────────────────

    /**
     * Load materialised schedule items for all drivers within the calendar window.
     */
    @task({ restartable: true }) *loadScheduleItems() {
        try {
            const items = yield this.store.query('schedule-item', {
                assignee_type: 'fleet-ops:driver',
                start_at_gte: this.windowStart,
                end_at_lte: this.windowEnd,
                limit: 500,
            });
            this.scheduleItems = items.toArray();
            yield this.loadScheduleExceptions.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Load approved ScheduleException records (time-off, sick leave, etc.)
     * within the calendar window to render as background blocks.
     */
    @task *loadScheduleExceptions() {
        try {
            const exceptions = yield this.store.query('schedule-exception', {
                subject_type: 'fleet-ops:driver',
                start_at_gte: this.windowStart,
                end_at_lte: this.windowEnd,
                limit: 200,
            });
            this.exceptions = exceptions.toArray();
        } catch (error) {
            // Non-critical — suppress and continue without exception blocks
            this.exceptions = [];
        }
    }

    // ── Calendar API ──────────────────────────────────────────────────────────

    @action
    setCalendarApi(calendar) {
        this.calendarApi = calendar;

        calendar.setOption('eventDidMount', (info) => {
            if (!info.event.extendedProps.scheduleItem) return;
            const item = info.event.extendedProps.scheduleItem;
            const driver = info.event.extendedProps.driver;
            const time = (value) => {
                const date = this.#onClock(value);
                return date ? format(date, 'HH:mm') : '';
            };
            const tooltip = `${driver?.name || 'Driver'}\n${time(item.start_at)}–${time(item.end_at)}`;
            info.tooltip = new Tooltip(info.el, { text: tooltip });
        });

        calendar.setOption('eventWillUnmount', (info) => {
            info.tooltip?.destroy();
        });
    }

    // ── Event handlers ────────────────────────────────────────────────────────

    /**
     * Handle clicking a shift event — opens the driver-shift edit modal.
     */
    @action
    onEventClick(info) {
        const { scheduleItem } = info.event.extendedProps;
        if (!scheduleItem) return;
        this.editShift(scheduleItem);
    }

    /** Open the driver-shift edit modal for a shift. */
    @action
    editShift(scheduleItem) {
        this.formSheet.show('modals/driver-shift', {
            title: this.intl.t('scheduler.edit-shift'),
            acceptButtonText: this.intl.t('common.save-changes'),
            acceptButtonIcon: 'save',
            item: scheduleItem,
            timeZone: this.timezone,
            confirm: async (modal) => {
                modal.startLoading();
                const options = modal.getOptions();
                try {
                    scheduleItem.setProperties({
                        title: options.title,
                        start_at: options.startAt,
                        end_at: options.endAt,
                        notes: options.notes,
                    });
                    await scheduleItem.save();
                    this.notifications.success(this.intl.t('scheduler.shift-updated'));
                    await this.loadScheduleItems.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * Handle drag-and-drop rescheduling — supports cross-driver reassignment.
     */
    @action
    async onEventDrop(info) {
        const { scheduleItem } = info.event.extendedProps;
        if (!scheduleItem) {
            info.revert();
            return;
        }

        try {
            scheduleItem.setProperties({
                // The calendar's dates are on the user's clock.
                start_at: fromWallClock(info.event.start, this.timezone).toISOString(),
                end_at: info.event.end ? fromWallClock(info.event.end, this.timezone).toISOString() : scheduleItem.end_at,
                assignee_uuid: info.newResource?.id || scheduleItem.assignee_uuid, // newResource.id is driver.id (see calendarResources)
            });
            await scheduleItem.save();
            this.notifications.success(this.intl.t('scheduler.shift-updated'));
        } catch (error) {
            info.revert();
            this.notifications.serverError(error);
        }
    }

    // ── Shift management ──────────────────────────────────────────────────────

    /**
     * Open the Add Shift modal, optionally pre-selecting a driver.
     */
    @action
    addShiftForDriver(driver) {
        this.formSheet.show('modals/add-driver-shift', {
            title: this.intl.t('scheduler.add-shift'),
            acceptButtonText: this.intl.t('scheduler.create-shift'),
            acceptButtonIcon: 'plus',
            drivers: this.drivers,
            selectedDriver: driver,
            timeZone: this.timezone,
            confirm: async (modal) => {
                modal.startLoading();
                const options = modal.getOptions();
                const targetDriver = options.selectedDriver || driver;

                try {
                    if (options.isRecurring) {
                        // Build RRULE-based ScheduleTemplate and apply it to the driver's Schedule
                        const template = this.store.createRecord('schedule-template', {
                            name: options.templateName || `${targetDriver.name} Recurring Schedule`,
                            rrule: options.rrule,
                            start_time: options.shiftStartTime,
                            end_time: options.shiftEndTime,
                            break_start_time: options.breakStartTime || null,
                            break_end_time: options.breakEndTime || null,
                            color: options.templateColor || '#6366f1',
                        });
                        const savedTemplate = await template.save();

                        // Find or create the driver's Schedule container
                        const schedules = await this.store.query('schedule', {
                            subject_type: 'fleet-ops:driver',
                            subject_uuid: targetDriver.id,
                            limit: 1,
                        });

                        let schedule;
                        if (schedules.length > 0) {
                            schedule = schedules.firstObject;
                        } else {
                            schedule = await this.store
                                .createRecord('schedule', {
                                    subject_type: 'fleet-ops:driver',
                                    subject_uuid: targetDriver.id,
                                    name: `${targetDriver.name} Schedule`,
                                    timezone: this.timezone,
                                    status: 'draft',
                                })
                                .save();
                        }

                        // Apply the template — core-api materialises ScheduleItems
                        await this.fetch.post(`schedule-templates/${savedTemplate.id}/apply`, {
                            subject_type: 'fleet-ops:driver',
                            subject_uuid: targetDriver.id,
                            schedule_uuid: schedule.id,
                            effective_from: options.recurrenceStartDate || new Date().toISOString(),
                            effective_until: options.recurrenceEndDate || null,
                        });

                        this.notifications.success(this.intl.t('scheduler.recurring-schedule-created'));
                    } else {
                        // Single one-off shift
                        const scheduleItem = this.store.createRecord('schedule-item', {
                            assignee_type: 'fleet-ops:driver',
                            assignee_uuid: targetDriver.id,
                            title: options.title || null,
                            start_at: options.startAt,
                            end_at: options.endAt,
                            notes: options.notes || null,
                            status: 'scheduled',
                        });
                        await scheduleItem.save();
                        this.notifications.success(this.intl.t('scheduler.shift-created'));
                    }

                    await this.loadScheduleItems.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * Open the Add Shift modal without a pre-selected driver.
     */
    @action
    addShift() {
        this.addShiftForDriver(null);
    }

    // ── Calendar navigation ───────────────────────────────────────────────────

    @action
    previousWeek() {
        this.calendarApi?.prev();
    }

    @action
    nextWeek() {
        this.calendarApi?.next();
    }

    @action
    goToToday() {
        this.calendarApi?.today();
    }
}
