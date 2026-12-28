import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, computed } from '@ember/object';
import { isNone } from '@ember/utils';
import { isValid as isValidDate, format as formatDate, subDays, isSameMonth } from 'date-fns';
import { later, next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import isObject from '@fleetbase/ember-core/utils/is-object';
import isJson from '@fleetbase/ember-core/utils/is-json';
import createFullCalendarEventFromOrder from '../../../utils/create-full-calendar-event-from-order';
import createFullCalendarEventFromScheduleItem from '../../../utils/create-full-calendar-event-from-schedule-item';
import { isOpen } from '../../../utils/active-order-groups';
import initialsOf from '../../../utils/initials-of';
import { fromWallClock, toWallClock, userTimezone } from '@fleetbase/ember-ui/utils/zoned-time';

/** HTML-escape a value for the calendar's html render hooks. */
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
}

/**
 * What the window bar says the calendar shows: a day ("Tue, May 5") or a
 * week ("May 4 – 10, 2026", "Apr 27 – May 3, 2026"). `end` is exclusive.
 *
 * @param {Date} start
 * @param {Date} end
 * @param {String} range 'day' or 'week'
 * @returns {String}
 */
export function rangeLabelOf(start, end, range) {
    if (!(start instanceof Date) || Number.isNaN(start.getTime())) {
        return '';
    }
    if (range === 'day' || !(end instanceof Date)) {
        return formatDate(start, 'EEE, MMM d');
    }
    const last = subDays(end, 1);
    return `${formatDate(start, 'MMM d')} – ${formatDate(last, isSameMonth(start, last) ? 'd' : 'MMM d')}, ${formatDate(last, 'yyyy')}`;
}

/** The lane of the orders that have a time and no driver. */
const UNASSIGNED_LANE = 'unassigned';

/** The driver whose lane it is, or null. */
function driverOfLane(lane) {
    return lane && lane !== UNASSIGNED_LANE ? lane : null;
}

function isScheduled(order) {
    return !isNone(order.scheduled_at) && isValidDate(new Date(order.scheduled_at));
}

// The ember-core socket service subscribes ~300 ms after listen() is called.
const SOCKET_SUBSCRIBE_SETTLE_MS = 500;

/**
 * OperationsSchedulerIndexController
 *
 * Unified order dispatch board controller.
 * All scheduling domain logic is delegated to the injected `scheduling` service.
 *
 * Calendar library: @event-calendar/core (MIT licensed).
 * This replaces FullCalendar Premium resource-timeline plugins which are
 * incompatible with Fleetbase's dual AGPL v3 / commercial license.
 *
 * Timezone handling
 * -----------------
 * @event-calendar/core has no timezone support — it reads the browser-local
 * fields of any Date and positions events at that wall-clock time (see
 * https://github.com/vkurko/calendar/issues/576).
 *
 * The solution (as recommended by the maintainer) is to convert all UTC dates
 * to "wall-clock" Dates whose local fields equal the time on the user's clock
 * (`toCalendarDate()` / `toWallClock()`), in the zone the user sees dates in
 * (`timezone`: their pick in the account menu, else their profile's, else the
 * browser's). EventCalendar's `@timeZone` then moves the now line and today
 * into that zone too.
 *
 * When the user drops or drags an event, the calendar returns a Date whose
 * local fields equal the visible wall-clock time.  `fromWallClock`
 * converts that back to a true UTC instant for the API.
 *
 * Data flow:
 *   Route -> store.query() -> Ember Data store
 *   Controller computed getters -> store.peekAll() -> reactive UI
 *   Socket service -> store.pushPayload() -> reactive UI (no page refresh)
 *
 * External drag-and-drop:
 *   Sidebar cards use native HTML5 draggable="true".
 *   onSidebarDragStart stores the dragged order reference.
 *   onCalendarDrop uses calendar.dateFromPoint(x, y) to resolve the target
 *   date and resource, then delegates to SchedulingService.assignOrder().
 */
/** A stop's name, unless the payload has none for it. */
function knownName(name) {
    return name && name !== 'None' ? name : null;
}

/** What an order is called on a card: its tracking number, else its id. */
export function orderTitleOf(order) {
    return order?.tracking || order?.public_id || '';
}

/** "Customer · Vehicle", with whichever of the two the order has. */
export function partiesOf(order) {
    const customer = order?.customer_name || order?.customer?.name || null;
    const vehicle = order?.vehicle_assigned?.displayName || order?.vehicle_assigned?.plate_number || null;
    return [customer, vehicle].filter(Boolean).join(' · ');
}

/**
 * An order's stops as one line: "Pickup → Dropoff", or for a multi-drop order
 * its first and last stop with how many lie between, "A → +3 stops → F".
 */
export function routeLabelOf(order, intl) {
    const waypoints = order?.payload?.isMultiDrop ? (order.payload.waypoints?.toArray?.() ?? order.payload.waypoints ?? []) : [];
    if (waypoints.length > 0) {
        const names = waypoints.map((stop) => knownName(stop?.name ?? stop?.street1)).filter(Boolean);
        if (names.length <= 2) {
            return names.join(' → ');
        }
        const between = names.length - 2;
        const more = intl?.t ? intl.t('scheduler.canvas.more-stops', { count: between }) : `+${between} stops`;
        return [names[0], more, names[names.length - 1]].join(' → ');
    }
    return [knownName(order?.pickupName), knownName(order?.dropoffName)].filter(Boolean).join(' → ');
}

export default class OperationsSchedulerIndexController extends Controller {
    @service formSheet;
    @service scheduling;
    @service socket;
    @service store;
    @service notifications;
    @service modalsManager;
    @service currentUser;
    @service intl;
    @service fetch;
    @service canvasShell;

    // UI State
    @tracked calendar = null;
    /** The day the calendar opens on: today, on the user's clock (a wall-clock Date). */
    @tracked viewDate = toWallClock(new Date(), userTimezone(this.currentUser));
    @tracked viewRange = 'week';
    @tracked searchQuery = '';
    @tracked activeFilters = [];
    @tracked selectedOrderIds = new Set();
    @tracked drivers = [];
    @tracked sidebarCollapsed = false;
    /** The dates the calendar shows, `{ start, end }` (end exclusive), as it reports them. */
    @tracked visibleDates = null;

    // Holds the order being dragged from the sidebar so onCalendarDrop can access it.
    _draggedOrder = null;

    // Revision counter — incremented after every successful save so that
    // @computed('_orderRevision') getters recompute even when Ember Data's
    // @each tracking misses a deep attribute change on an existing record.
    @tracked _orderRevision = 0;

    // -------------------------------------------------------------------------
    // Reactive Computed Getters
    // -------------------------------------------------------------------------

    @computed('_orderRevision', 'store')
    get allActiveOrders() {
        // Return every order that is not finished, whatever its order type calls the
        // step it is at — no date window filtering. The calendar renders only what falls
        // in the visible range; unscheduled orders appear in the sidebar panel. Past
        // orders are kept for historical context and future orders are always visible
        // regardless of current view.
        return this.store.peekAll('order').filter(isOpen);
    }

    @computed('allActiveOrders.@each.scheduled_at', 'searchQuery', 'searchQuery.length', 'activeFilters.[]')
    get unscheduledOrders() {
        let orders = this.allActiveOrders.filter((o) => isNone(o.scheduled_at) || !isValidDate(new Date(o.scheduled_at)));
        if (this.searchQuery && this.searchQuery.length >= 2) {
            const q = this.searchQuery.toLowerCase();
            orders = orders.filter((o) => {
                return (o.public_id ?? '').toLowerCase().includes(q) || (o.tracking ?? '').toLowerCase().includes(q) || (o.payload?.dropoff?.address ?? '').toLowerCase().includes(q);
            });
        }
        this.activeFilters.forEach((filter) => {
            if (filter.type === 'type') orders = orders.filter((o) => o.type === filter.value);
            if (filter.type === 'priority') orders = orders.filter((o) => o.priority === filter.value);
        });
        return orders;
    }

    @computed('allActiveOrders.@each.{driver_assigned_uuid,scheduled_at,status}', 'canvasShell.isCanvas', 'isCanvas', 'timezone')
    get calendarEvents() {
        const tz = this.timezone;
        const events = this.allActiveOrders.filter(isScheduled).map((o) => createFullCalendarEventFromOrder(o, tz));
        // The calendar leaves out what belongs to no lane.
        events.forEach((event) => {
            event.resourceId ??= UNASSIGNED_LANE;
        });
        // The canvas colours a tile by its status class (eventClassNames), not inline.
        if (this.isCanvas) {
            events.forEach((event) => {
                delete event.backgroundColor;
                delete event.borderColor;
                delete event.textColor;
            });
        }
        return events;
    }

    @computed('drivers.[]', 'allActiveOrders.@each.{scheduled_at,driver_assigned_uuid}')
    get calendarResources() {
        const lanes = this.drivers.map((driver) => {
            const assignedCount = this.allActiveOrders.filter((o) => o.driver_assigned_uuid === driver.id && !isNone(o.scheduled_at)).length;
            const maxCapacity = driver.max_daily_orders ?? 10;
            const pct = Math.round((assignedCount / maxCapacity) * 100);
            return {
                id: driver.id,
                title: driver.name,
                extendedProps: {
                    driver,
                    workload: { assigned: assignedCount, capacity: maxCapacity, percentage: Math.min(pct, 100) },
                },
            };
        });

        // Orders with a time and no driver yet come first, while there are any: they are still to plan.
        const hasUnassigned = this.allActiveOrders.some((o) => isScheduled(o) && isNone(o.driver_assigned_uuid));
        return hasUnassigned ? [{ id: UNASSIGNED_LANE, title: this.intl.t('scheduler.order-sheet.unassigned') }, ...lanes] : lanes;
    }

    @computed('drivers.@each.currentShift', 'timezone')
    get backgroundEvents() {
        const tz = this.timezone;
        const events = [];
        this.drivers.forEach((driver) => {
            const shift = driver.currentShift;
            if (shift) {
                events.push(
                    createFullCalendarEventFromScheduleItem(shift, driver, tz, {
                        display: 'background',
                        backgroundColor: 'rgba(99, 102, 241, 0.08)',
                        borderColor: 'rgba(99, 102, 241, 0.25)',
                    })
                );
            }
        });
        return events;
    }

    @computed('calendarEvents.[]', 'backgroundEvents.[]')
    get allCalendarEvents() {
        return [...this.calendarEvents, ...this.backgroundEvents];
    }

    /**
     * The view name string passed to EventCalendar's @view arg.
     * @event-calendar/core uses 'resourceTimelineDay' / 'resourceTimelineWeek'
     * identical to FullCalendar's naming convention.
     */
    get currentCalendarView() {
        const viewMap = { day: 'resourceTimelineDay', week: 'resourceTimelineWeek' };
        return viewMap[this.viewRange] ?? 'resourceTimelineDay';
    }

    /**
     * Minimal header toolbar — only the date title is shown.
     * Navigation (prev/next/today) and view-range buttons are already
     * provided by the section header above the calendar, so we suppress
     * the duplicates here.
     */
    get calendarHeaderToolbar() {
        // On the canvas the date is in the window bar (R1).
        return this.isCanvas ? { start: '', center: '', end: '' } : { start: '', center: 'title', end: '' };
    }

    /**
     * Returns the IANA timezone string for the current organisation.
     * Falls back to the browser's local timezone when the company record has
     * not yet loaded or has no timezone set.
     *
     * @returns {string}  e.g. 'Asia/Singapore', 'America/New_York'
     */
    get companyTimezone() {
        return this.currentUser?.company?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone;
    }

    /**
     * The zone the board shows: the one the user picked (account menu), else
     * their profile's, else the browser's. Every date on the board, the
     * calendar's now line and today included, is in it.
     *
     * @returns {string}
     */
    get timezone() {
        return userTimezone(this.currentUser);
    }

    /**
     * Options passed to the EventCalendar @options arg.
     * These control display formatting only — timezone conversion is handled
     * by toCalendarDate() before events reach the calendar.
     *
     * @returns {object}
     */
    @computed('currentUser.company.timezone', 'onDatesSet')
    get calendarOptions() {
        return {
            // The window bar's date follows the calendar (R1); set after the calendar's own render.
            datesSet: this.onDatesSet,
            // Each order tile carries its status, which the canvas colours by.
            eventClassNames: ({ event }) => (event?.extendedProps?.status ? [`is-${event.extendedProps.status}`] : []),
            slotLabelFormat: { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' },
            eventTimeFormat: { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' },
            dayHeaderFormat: { weekday: 'short', month: 'numeric', day: 'numeric' },
        };
    }

    /**
     * The current moment expressed as a "fake local" Date in the company
     * timezone.  Passed to the calendar as the `now` option so that the
     * current-time indicator appears at the correct position on the timeline.
     *
     * @returns {Date}
     */
    @computed('timezone')
    get calendarNow() {
        return toWallClock(new Date(), this.timezone);
    }

    /** Full 24-hour day visible on the timeline. */
    get calendarSlotMinTime() {
        return '00:00:00';
    }

    get calendarSlotMaxTime() {
        return '24:00:00';
    }

    // -------------------------------------------------------------------------
    // EventCalendar Render Hooks
    // -------------------------------------------------------------------------

    /**
     * Renders the resource label cell for each driver row.
     * Returns an HTML string that EventCalendar injects into the label cell.
     * Shows driver name and a full-width capacity bar.
     */
    /** The calendar moved: the window bar's date follows, after the calendar's render. */
    @action onDatesSet({ start, end }) {
        next(() => {
            if (!this.isDestroying && !this.isDestroyed) {
                this.visibleDates = { start, end };
            }
        });
    }

    /** The window bar's date (R1). */
    get rangeLabel() {
        const { start, end } = this.visibleDates ?? {};
        return rangeLabelOf(start ?? this.viewDate, end, this.viewRange);
    }

    /** An unscheduled row's route, "Pickup → Dropoff", with what is known of it. */
    @action routeOf(order) {
        return routeLabelOf(order, this.intl);
    }

    /** What an order is called: its tracking number, else its id. */
    @action titleOf(order) {
        return orderTitleOf(order);
    }

    /** Who an order is for and what carries it: "Acme Ltd · Truck 4", with what is known. */
    @action partiesOf(order) {
        return partiesOf(order);
    }

    /** An unscheduled row's time window, "09:00–12:00", or ''. */
    @action timeWindowOf(order) {
        const start = order?.time_window_start ? new Date(order.time_window_start) : null;
        const end = order?.time_window_end ? new Date(order.time_window_end) : null;
        const time = (date) => (date && isValidDate(date) ? formatDate(toWallClock(date, this.timezone), 'HH:mm') : '');
        return [time(start), time(end)].filter(Boolean).join('–');
    }

    get isCanvas() {
        return Boolean(this.canvasShell?.isCanvas);
    }

    @action renderResourceLabel({ resource }) {
        const { driver, workload } = resource.extendedProps ?? {};
        if (!driver) {
            const title = resource.title ?? '';
            return this.isCanvas ? { html: `<div class="fleetops-scheduler-driver"><div class="fleetops-scheduler-driver-name"><strong>${escapeHtml(title)}</strong></div></div>` } : title;
        }
        const { assigned = 0, capacity = 10, percentage = 0 } = workload ?? {};
        if (this.isCanvas) {
            const tone = percentage >= 90 ? 'is-full' : percentage >= 70 ? 'is-busy' : '';
            return {
                html: `<div class="fleetops-scheduler-driver ${tone}">
                    <div class="fleetops-scheduler-driver-name"><span class="fleetops-scheduler-avatar" aria-hidden="true">${escapeHtml(initialsOf(driver.name))}</span><strong>${escapeHtml(driver.name)}</strong></div>
                    <div class="fleetops-scheduler-driver-load"><span class="fleetops-scheduler-load-bar"><span style="width:${Number(percentage) || 0}%"></span></span><span>${Number(assigned) || 0}/${Number(capacity) || 0}</span></div>
                </div>`,
            };
        }
        const barColour = percentage >= 90 ? '#ef4444' : percentage >= 70 ? '#f59e0b' : '#6366f1';
        return {
            html: `<div class="ec-resource-label-inner" style="width:100%;box-sizing:border-box;padding:4px 8px;">
                <div style="font-size:0.75rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;width:100%;">${driver.name ?? ''}</div>
                <div style="display:flex;align-items:center;gap:4px;margin-top:3px;width:100%;">
                    <div style="flex:1;min-width:0;height:4px;background:#374151;border-radius:9999px;overflow:hidden;">
                        <div style="height:100%;width:${percentage}%;background:${barColour};border-radius:9999px;transition:width 0.3s;"></div>
                    </div>
                    <span style="font-size:0.625rem;color:#9ca3af;white-space:nowrap;flex-shrink:0;">${assigned}/${capacity}</span>
                </div>
            </div>`,
        };
    }

    /**
     * Renders the event tile content inside the timeline.
     * Returns an HTML string for order events; shift background events render
     * with no custom content (EventCalendar handles background display natively).
     * Shows: tracking number, status badge, driver name, scheduled time, destination.
     */
    @action renderEventContent({ event }) {
        if (event.display === 'background') return null;
        const { order, status } = event.extendedProps ?? {};
        const tracking = orderTitleOf(order) || event.title || '';
        const driverName = order?.driver_assigned?.name ?? order?.get?.('driver_assigned.name') ?? '';
        const destination = order?.pickupName ?? order?.get?.('pickupName') ?? '';
        // The tile's own start is on the user's clock; the model's time is the browser's.
        const scheduledTime = event.start instanceof Date && isValidDate(event.start) ? formatDate(event.start, 'HH:mm') : '';
        if (this.isCanvas) {
            const meta = [scheduledTime, partiesOf(order)].filter(Boolean).join(' · ');
            const route = routeLabelOf(order, this.intl);
            return {
                html: `<div class="fleetops-scheduler-event"><strong>${escapeHtml(tracking)}</strong>${meta ? `<span>${escapeHtml(meta)}</span>` : ''}${route ? `<span>${escapeHtml(route)}</span>` : ''}</div>`,
            };
        }
        const statusLabel = status ? status.charAt(0).toUpperCase() + status.slice(1) : '';
        const metaLine = [scheduledTime, driverName].filter(Boolean).join(' · ');
        return {
            html: `<div style="display:flex;flex-direction:column;gap:2px;padding:2px 0;overflow:hidden;height:100%;">
                <div style="display:flex;align-items:center;gap:4px;flex-wrap:nowrap;">
                    <span style="width:7px;height:7px;border-radius:50%;background:#ffffff;opacity:0.9;flex-shrink:0;"></span>
                    <span style="font-size:0.72rem;font-weight:700;color:#ffffff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1;min-width:0;">${tracking}</span>
                    <span style="font-size:0.58rem;background:rgba(255,255,255,0.2);color:#ffffff;border-radius:3px;padding:1px 4px;white-space:nowrap;flex-shrink:0;">${statusLabel}</span>
                </div>
                ${metaLine ? `<div style="font-size:0.65rem;color:rgba(255,255,255,0.85);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${metaLine}</div>` : ''}
                ${destination ? `<div style="font-size:0.65rem;color:rgba(255,255,255,0.7);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">→ ${destination}</div>` : ''}
            </div>`,
        };
    }

    // -------------------------------------------------------------------------
    // Sidebar Selection
    // -------------------------------------------------------------------------

    get selectedOrders() {
        return this.unscheduledOrders.filter((o) => this.selectedOrderIds.has(o.id));
    }

    get hasSelection() {
        return this.selectedOrderIds.size > 0;
    }

    @action isOrderSelected(orderId) {
        return this.selectedOrderIds.has(orderId);
    }

    @action toggleOrderSelection(orderId) {
        const next = new Set(this.selectedOrderIds);
        next.has(orderId) ? next.delete(orderId) : next.add(orderId);
        this.selectedOrderIds = next;
    }

    get allSelected() {
        return this.unscheduledOrders.length > 0 && this.unscheduledOrders.every((o) => this.selectedOrderIds.has(o.id));
    }

    @action toggleAllOrders() {
        return this.allSelected ? this.clearSelection() : this.selectAllOrders();
    }

    @action selectAllOrders() {
        this.selectedOrderIds = new Set(this.unscheduledOrders.map((o) => o.id));
    }

    @action clearSelection() {
        this.selectedOrderIds = new Set();
    }

    // -------------------------------------------------------------------------
    // Debounced Sidebar Search
    // -------------------------------------------------------------------------

    @task({ restartable: true })
    *searchTask(query) {
        yield new Promise((resolve) => setTimeout(resolve, 300));
        this.searchQuery = query;
    }

    @action onSearchInput(event) {
        this.searchTask.perform(event.target.value);
    }

    @action clearSearch() {
        this.searchQuery = '';
    }

    // -------------------------------------------------------------------------
    // EventCalendar Lifecycle
    // -------------------------------------------------------------------------

    /**
     * Receives the EventCalendar instance once it is mounted.
     * The instance exposes: setOption(), getOption(), prev(), next(),
     * getEventById(), removeEventById(), updateEvent(), dateFromPoint().
     */
    @action setCalendarApi(calendar) {
        this.calendar = calendar;
    }

    // -------------------------------------------------------------------------
    // Drag-and-Drop: External Drop from Sidebar (native HTML5)
    // -------------------------------------------------------------------------

    /**
     * Called on dragstart for each sidebar order card.
     * Stores the order reference so onCalendarDrop can retrieve it.
     */
    @action onSidebarDragStart(order, event) {
        this._draggedOrder = order;
        // Set a minimal dataTransfer payload as a fallback identifier.
        event.dataTransfer.setData('text/plain', order.id);
        event.dataTransfer.effectAllowed = 'move';
    }

    /**
     * Prevents the browser's default "no drop" behaviour so the drop event fires.
     * Also sets a data attribute on the timeline container to trigger the CSS
     * drag-over highlight, and moves a thin cursor line to the exact drop column.
     */
    @action onCalendarDragOver(event) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        const el = document.getElementById('fleet-ops-scheduler-timeline');
        if (!el) return;
        el.dataset.draggingOver = 'true';
        // Move the drop-cursor indicator to the current pointer X position.
        const ecMain = el.querySelector('.ec-main');
        if (ecMain) {
            let cursor = ecMain.querySelector('.ec-drop-cursor');
            if (!cursor) {
                cursor = document.createElement('div');
                cursor.className = 'ec-drop-cursor';
                ecMain.style.position = 'relative';
                ecMain.appendChild(cursor);
            }
            const rect = ecMain.getBoundingClientRect();
            const scrollLeft = ecMain.scrollLeft;
            cursor.style.left = event.clientX - rect.left + scrollLeft + 'px';
        }
    }

    /**
     * Clears the drag-over highlight and removes the cursor indicator when the
     * pointer genuinely exits the timeline container (not just moves to a child).
     */
    @action onCalendarDragLeave(event) {
        const el = document.getElementById('fleet-ops-scheduler-timeline');
        if (el && !el.contains(event.relatedTarget)) {
            delete el.dataset.draggingOver;
            const cursor = el.querySelector('.ec-drop-cursor');
            if (cursor) cursor.remove();
        }
    }

    /**
     * Handles a sidebar card being dropped onto the EventCalendar timeline.
     * Uses calendar.dateFromPoint(x, y) to resolve the target date and resource
     * from the drop coordinates — this is the @event-calendar/core equivalent
     * of FullCalendar's onDrop / eventReceive callback.
     *
     * dateFromPoint() returns a Date whose LOCAL fields equal the wall-clock
     * time the user sees on screen (because the calendar stored the "fake local"
     * dates we passed in, and returns them the same way).  We reinterpret those
     * local fields as a true UTC instant using the company timezone.
     */
    @action async onCalendarDrop(event) {
        event.preventDefault();
        // Clear the drag-over highlight and cursor indicator.
        const timelineEl = document.getElementById('fleet-ops-scheduler-timeline');
        if (timelineEl) {
            delete timelineEl.dataset.draggingOver;
            const cursor = timelineEl.querySelector('.ec-drop-cursor');
            if (cursor) cursor.remove();
        }
        const order = this._draggedOrder;
        this._draggedOrder = null;
        if (!order || !this.calendar) return;

        // Preserve scroll position so the drop doesn't reset the timeline view.
        const ecMain = timelineEl?.querySelector('.ec-main');
        const savedScrollLeft = ecMain ? ecMain.scrollLeft : 0;
        const savedScrollTop = ecMain ? ecMain.scrollTop : 0;

        // Resolve drop position to a date + resource using EventCalendar's API.
        const dropInfo = this.calendar.dateFromPoint(event.clientX, event.clientY);
        if (!dropInfo) return;
        const { date, resource } = dropInfo;
        const driverId = driverOfLane(resource?.id);

        // dateFromPoint() returns a Date whose local fields equal the wall-clock
        // time visible on screen.  Convert to a true UTC instant for the API.
        const scheduledAt = date ? fromWallClock(date, this.timezone) : new Date();

        const result = await this.scheduling.assignOrder(order, driverId, scheduledAt);

        // Bump the revision counter so allActiveOrders / unscheduledOrders
        // recompute immediately — this removes the order from the sidebar.
        if (!result.error) {
            this._orderRevision += 1;
        }

        // Restore scroll position after the calendar re-renders.
        if (ecMain) {
            requestAnimationFrame(() => {
                ecMain.scrollLeft = savedScrollLeft;
                ecMain.scrollTop = savedScrollTop;
            });
        }

        if (result.hasConflict) {
            this._showConflictModal(order, driverId, scheduledAt, result.conflicts);
        }
    }

    // -------------------------------------------------------------------------
    // Drag-and-Drop: Reschedule Existing Event (internal timeline drag)
    // -------------------------------------------------------------------------

    /**
     * Handles an existing calendar event being dragged to a new time/resource.
     * @event-calendar/core eventDrop info shape:
     *   { event, oldEvent, oldResource, newResource, delta, revert, jsEvent, view }
     * event.resourceIds[0] replaces FullCalendar's event.getResources()[0]?.id
     */
    @action async rescheduleEventFromDrag(info) {
        const { event, revert } = info;
        const { start, end, extendedProps } = event;
        const tz = this.timezone;
        const lane = event.resourceIds?.[0];
        if (extendedProps?.scheduleItem) {
            // Shift block drag — update the ScheduleItem record directly.
            const scheduleItem = extendedProps.scheduleItem;
            const newResourceId = driverOfLane(lane);
            try {
                scheduleItem.set('start_at', fromWallClock(start, tz));
                scheduleItem.set('end_at', fromWallClock(end ?? start, tz));
                if (newResourceId) scheduleItem.set('assignee_uuid', newResourceId);
                await scheduleItem.save();
                this.notifications.success(this.intl.t('scheduler.shift-updated'));
            } catch (error) {
                this.notifications.serverError(error);
                revert();
            }
            return;
        }
        // Order event drag — delegate to SchedulingService.
        const order = this.store.peekRecord('order', event.id);
        if (!order) return;
        if (lane === UNASSIGNED_LANE && order.driver_assigned_uuid) {
            // Scheduling sets a driver; it does not take one off.
            revert();
            this.notifications.info(this.intl.t('scheduler.unassign-from-order'));
            return;
        }
        const newDriverId = driverOfLane(lane) ?? order.driver_assigned_uuid ?? null;
        const result = await this.scheduling.assignOrder(order, newDriverId, fromWallClock(start, tz));
        const tzStart = fromWallClock(start, tz);
        if (result.hasConflict) {
            revert();
            this._showConflictModal(order, newDriverId, tzStart, result.conflicts);
        } else if (result.error) {
            revert();
        } else {
            this._orderRevision += 1;
        }
    }

    // -------------------------------------------------------------------------
    // Event Click
    // -------------------------------------------------------------------------

    /**
     * @event-calendar/core eventClick info shape: { event, el, jsEvent, view }
     * Identical to FullCalendar — no changes needed to the info object access.
     */
    @action viewOrderAsEvent(info) {
        const { event } = info;
        if (event.extendedProps?.scheduleItem) return this._viewShiftEvent(event);
        const order = this.store.peekRecord('order', event.id);
        if (order) this.viewEvent(order);
    }

    /** The order whose schedule sheet is open (Order::ScheduleSheet), else null. */
    @tracked sheetOrder = null;

    @action viewEvent(order) {
        this.sheetOrder = order;
    }

    @action closeOrderSheet() {
        this.sheetOrder = null;
    }

    /** The sheet moved or unscheduled its order: recompute the board's lists. */
    @action didChangeSchedule() {
        this._orderRevision += 1;
    }

    @action showScheduleConflict(order, driverId, scheduledAt, conflicts) {
        this._showConflictModal(order, driverId, scheduledAt, conflicts);
    }

    _viewShiftEvent(event) {
        const { scheduleItem, driver } = event.extendedProps;
        this.formSheet.show('modals/driver-shift', {
            title: driver ? `${driver.name} — ${this.intl.t('scheduler.shift')}` : this.intl.t('scheduler.shift'),
            scheduleItem,
            driver,
            timeZone: this.timezone,
            confirm: async (modalsManager, done) => {
                modalsManager.startLoading();
                try {
                    await scheduleItem.save();
                    this.notifications.success(this.intl.t('scheduler.shift-updated'));
                    done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modalsManager.stopLoading();
                }
            },
            delete: async (modalsManager, done) => {
                modalsManager.startLoading();
                try {
                    await scheduleItem.destroyRecord();
                    this.notifications.success(this.intl.t('scheduler.shift-deleted'));
                    done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modalsManager.stopLoading();
                }
            },
        });
    }

    // -------------------------------------------------------------------------
    // Add Driver Shift
    // -------------------------------------------------------------------------

    @action addDriverShift() {
        this.formSheet.show('modals/add-driver-shift', {
            title: this.intl.t('scheduler.add-shift'),
            acceptButtonText: this.intl.t('scheduler.create-shift'),
            acceptButtonIcon: 'plus',
            drivers: this.drivers,
            timeZone: this.timezone,
            confirm: async (modalsManager, done) => {
                modalsManager.startLoading();
                const options = modalsManager.getOptions();
                const targetDriver = options.selectedDriver;
                try {
                    if (options.isRecurring) {
                        const template = this.store.createRecord('schedule-template', {
                            name: options.templateName || `${targetDriver?.name} Recurring Schedule`,
                            rrule: options.rrule,
                            start_time: options.shiftStartTime,
                            end_time: options.shiftEndTime,
                            break_start_time: options.breakStartTime || null,
                            break_end_time: options.breakEndTime || null,
                            color: options.templateColor || '#6366f1',
                        });
                        const savedTemplate = await template.save();
                        const schedules = await this.store.query('schedule', { subject_type: 'driver', subject_uuid: targetDriver.id, limit: 1 });
                        let schedule;
                        if (schedules.length > 0) {
                            schedule = schedules.firstObject;
                        } else {
                            schedule = await this.store
                                .createRecord('schedule', {
                                    subject_type: 'driver',
                                    subject_uuid: targetDriver.id,
                                    name: `${targetDriver.name} Schedule`,
                                    timezone: this.companyTimezone,
                                    status: 'draft',
                                })
                                .save();
                        }
                        await this.fetch.post(`schedule-templates/${savedTemplate.id}/apply`, {
                            subject_type: 'driver',
                            subject_uuid: targetDriver.id,
                            schedule_uuid: schedule.id,
                            effective_from: options.recurrenceStartDate || new Date().toISOString(),
                            effective_until: options.recurrenceEndDate || null,
                        });
                        this.notifications.success(this.intl.t('scheduler.recurring-schedule-created'));
                    } else {
                        const scheduleItem = this.store.createRecord('schedule-item', {
                            assignee_type: 'driver',
                            assignee_uuid: targetDriver?.id,
                            title: options.title || null,
                            start_at: options.startAt,
                            end_at: options.endAt,
                            notes: options.notes || null,
                            status: 'scheduled',
                        });
                        await scheduleItem.save();
                        this.notifications.success(this.intl.t('scheduler.shift-created'));
                    }
                    done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modalsManager.stopLoading();
                }
            },
        });
    }

    // -------------------------------------------------------------------------
    // Bulk Operations
    // -------------------------------------------------------------------------

    @action openBulkAssignModal() {
        if (!this.hasSelection) return;
        const orders = this.selectedOrders;
        this.modalsManager.show('modals/bulk-assign-orders', {
            title: this.intl.t('scheduler.bulk-assign-title', { count: orders.length }),
            orders,
            drivers: this.drivers,
            confirm: async (modalsManager, done) => {
                modalsManager.startLoading();
                const { driver, date } = modalsManager.getOptions();
                try {
                    await this.scheduling.bulkAssign(orders, driver.id, date);
                    this.clearSelection();
                    this.notifications.success(this.intl.t('scheduler.bulk-assign-success', { count: orders.length }));
                    done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modalsManager.stopLoading();
                }
            },
        });
    }

    // -------------------------------------------------------------------------
    // Conflict Resolution
    // -------------------------------------------------------------------------

    _showConflictModal(order, driverId, scheduledAt, conflicts) {
        const driver = this.store.peekRecord('driver', driverId);
        this.modalsManager.show('modals/scheduling-conflict', {
            title: this.intl.t('scheduler.conflict-title'),
            order,
            driver,
            conflicts,
            scheduledAt,
            assignAnyway: async (modalsManager, done) => {
                modalsManager.startLoading();
                await this.scheduling.assignOrder(order, driverId, scheduledAt, { skipConflictCheck: true });
                done();
            },
            autoAdjust: async (modalsManager, done) => {
                modalsManager.startLoading();
                const bestFit = await this.scheduling.findBestFit(driverId, order);
                await this.scheduling.assignOrder(order, driverId, bestFit, { skipConflictCheck: true });
                done();
            },
        });
    }

    // -------------------------------------------------------------------------
    // Undo / Redo
    // -------------------------------------------------------------------------

    @action undo() {
        return this.scheduling.undo();
    }

    @action redo() {
        return this.scheduling.redo();
    }

    // -------------------------------------------------------------------------
    // Real-Time Socket Subscriptions
    // -------------------------------------------------------------------------

    // Names of the socket channels this board opened, so teardown closes only those
    // and leaves every other subscription (chat, notifications, ...) alone.
    _socketChannelNames = new Set();

    /** The socket's handle on each of those channels, by name; closing it stops only this listener. */
    _socketHandles = new Map();

    @action async subscribeToRealTimeUpdates() {
        const drivers = this.drivers ?? [];
        const names = this._socketChannelNames;
        await Promise.all(
            drivers.map(async (driver) => {
                if (!driver?.id) return;
                const channelName = `driver.${driver.id}`;
                if (names.has(channelName)) return;
                names.add(channelName);
                const handle = await this.socket.listen(channelName, (payload) => this._handleDriverSocketEvent(payload));
                if (typeof handle?.close !== 'function') return;
                if (names === this._socketChannelNames) {
                    this._socketHandles.set(channelName, handle);
                } else {
                    // The board was left while this channel was opening.
                    handle.close();
                }
            })
        );
    }

    @action unsubscribeFromRealTimeUpdates() {
        const names = this._socketChannelNames;
        this._socketChannelNames = new Set();
        if (!this.socket || names.size === 0) return;

        const handles = this._socketHandles;
        this._socketHandles = new Map();
        handles.forEach((handle, name) => {
            handle.close();
            names.delete(name);
        });
        if (names.size === 0) return;

        // A socket service without handles: its channels are closed by name.
        const remaining = this._closeOpenedChannels(names);
        if (remaining.size === 0) return;

        // The socket service subscribes after a short delay, so a channel requested just before
        // teardown may not exist yet: sweep once more after that delay.
        later(this, () => this._closeOpenedChannels(remaining), SOCKET_SUBSCRIBE_SETTLE_MS);
    }

    /**
     * Close the socket's channels with the given names, except any the board has opened again
     * since. Returns the names that had no channel yet.
     */
    _closeOpenedChannels(names) {
        const remaining = new Set([...names].filter((name) => !this._socketChannelNames.has(name)));
        const channels = Array.isArray(this.socket.channels) ? this.socket.channels : [];
        for (const channel of channels) {
            if (!names.has(channel?.name) || this._socketChannelNames.has(channel.name)) continue;
            remaining.delete(channel.name);
            channel.close();
        }

        return remaining;
    }

    _handleDriverSocketEvent({ event, data } = {}) {
        if (!data?.id) return;
        if (event === 'driver.location_changed') return;
        try {
            this.store.pushPayload('driver', { driver: data });
        } catch {
            /* ignore */
        }
    }

    // -------------------------------------------------------------------------
    // View Navigation
    // -------------------------------------------------------------------------

    /**
     * Navigation uses EventCalendar's setOption/getOption API:
     *   calendar.setOption('date', newDate)  replaces calendar.today() / gotoDate()
     *   calendar.getOption('date')           replaces calendar.getDate()
     *   calendar.setOption('view', viewName) replaces calendar.changeView()
     *   calendar.prev() / calendar.next()    are identical in both libraries
     */
    @action goToToday() {
        // Use the company-local "today" so the calendar highlights the correct day.
        this.viewDate = toWallClock(new Date(), this.timezone);
        this.calendar?.setOption('date', this.viewDate);
    }

    @action goToPrev() {
        this.calendar?.prev();
        const d = this.calendar?.getOption('date');
        if (d) this.viewDate = d;
    }

    @action goToNext() {
        this.calendar?.next();
        const d = this.calendar?.getOption('date');
        if (d) this.viewDate = d;
    }

    @action setViewRange(range) {
        this.viewRange = range;
        // currentCalendarView getter returns the correct view name string.
        // EventCalendar re-renders reactively when @view arg changes, but we
        // also call setOption for immediate imperative update if needed.
        this.calendar?.setOption('view', this.currentCalendarView);
    }

    // -------------------------------------------------------------------------
    // Legacy helpers (adapted for @event-calendar/core API)
    // -------------------------------------------------------------------------

    /**
     * Removes an event from the calendar by ID.
     * @event-calendar/core uses removeEventById(id) instead of event.remove().
     */
    removeEvent(event) {
        if (isObject(event) && typeof event.id === 'string') {
            this.calendar?.removeEventById(event.id);
            return true;
        }
        if (isJson(event)) {
            event = JSON.parse(event);
            this.calendar?.removeEventById(event.id);
            return true;
        }
        if (typeof event === 'string') {
            this.calendar?.removeEventById(event);
            return true;
        }
        return false;
    }

    /**
     * Retrieves an event object from the calendar by ID.
     * @event-calendar/core uses getEventById(id) — same method name as FullCalendar.
     */
    getEvent(event) {
        if (isJson(event)) {
            event = JSON.parse(event);
            return this.calendar?.getEventById(event.id);
        }
        if (typeof event === 'string') return this.calendar?.getEventById(event);
        return event;
    }

    /**
     * Updates a single property on a calendar event.
     * @event-calendar/core uses updateEvent({...event, [prop]: value})
     * instead of FullCalendar's event.setProp(prop, value).
     */
    setEventProperty(event, prop, value) {
        const eventInstance = this.getEvent(event);
        if (eventInstance) {
            this.calendar?.updateEvent({ ...eventInstance, [prop]: value });
            return true;
        }
        return false;
    }
}
