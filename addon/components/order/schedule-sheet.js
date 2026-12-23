import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { isNone } from '@ember/utils';
import { task } from 'ember-concurrency';
import { addMinutes, format as formatDate, formatDistanceToNowStrict, isValid, isSameDay } from 'date-fns';
import { toWallClock } from '@fleetbase/ember-ui/utils/zoned-time';
import { isOpen } from '../../utils/active-order-groups';
import { humanizeStatus } from '../../utils/orders-canvas-context';
import initialsOf from '../../utils/initials-of';

/** A Date for a value, or null. */
function dateOf(value) {
    if (isNone(value)) {
        return null;
    }
    const date = value instanceof Date ? value : new Date(value);
    return isValid(date) ? date : null;
}

/** The name of a stop: its place's name, else its first address line. */
function stopName(stop) {
    const place = stop?.place ?? stop;
    const name = place?.name;
    return name && name !== 'None' ? name : place?.street1 || place?.address || null;
}

/** A stop's address, unless it says no more than its name. */
function stopAddress(stop, name) {
    const place = stop?.place ?? stop;
    const address = place?.address || [place?.street1, place?.city].filter(Boolean).join(', ');
    return address && address !== name ? address : null;
}

/**
 * `Order::ScheduleSheet` — what opens when a scheduled (or unscheduled) order is
 * clicked on the Scheduler: the order at a glance and its schedule, editable in
 * place. A Sheet on the canvas, the right-hand Overlay in the classic layout
 * (`Layout::OverlaySheet`).
 *
 * ```hbs
 * <Order::ScheduleSheet
 *     @order={{this.sheetOrder}}
 *     @drivers={{this.drivers}}
 *     @timeZone={{this.timezone}}
 *     @onClose={{this.closeOrderSheet}}
 *     @onSaved={{this.didChangeSchedule}}
 *     @onConflict={{this.showScheduleConflict}}
 * />
 * ```
 *
 * - `@drivers` the drivers the board plans for (the driver picker's options)
 * - `@timeZone` the zone the board shows dates in
 * - `@onSaved(order)` after the schedule or driver changed
 * - `@onConflict(order, driverId, scheduledAt, conflicts)` when saving would overlap the driver's other orders
 *
 * The date, time and driver are a draft until Save; the schedule goes through the
 * scheduling service (its conflict check, its undo history and the schedule endpoint,
 * which moves the order onto the driver's route for that day).
 */
export default class OrderScheduleSheetComponent extends Component {
    @service scheduling;
    @service store;
    @service orderActions;
    @service notifications;
    @service abilities;
    @service intl;

    /** The new start, while one is picked and not saved (an instant). */
    @tracked draftAt = null;
    /** The new driver, while one is picked and not saved; `undefined` while untouched. */
    @tracked draftDriver = undefined;
    /** Bumped to rebuild the date and time fields from the saved value. */
    @tracked revision = 0;

    get order() {
        return this.args.order;
    }

    get timeZone() {
        return this.args.timeZone;
    }

    get canSchedule() {
        return this.abilities.can('fleet-ops update order') && !this.hasEnded;
    }

    get canAssign() {
        return this.abilities.can('fleet-ops assign-driver-for order') && !this.hasEnded;
    }

    get hasEnded() {
        return ['canceled', 'cancelled', 'completed'].includes(String(this.order?.status ?? '').toLowerCase());
    }

    // ---------------------------------------------------------------------
    // Identity
    // ---------------------------------------------------------------------

    get title() {
        return this.order?.tracking || this.order?.public_id || '';
    }

    get meta() {
        const order = this.order;
        const type = order?.type ? humanizeStatus(order.type) : null;
        const id = order?.tracking && order?.public_id ? order.public_id : null;
        return [type, id].filter(Boolean).join(' · ');
    }

    get statusLabel() {
        return humanizeStatus(this.order?.status);
    }

    get statusTone() {
        const status = String(this.order?.status ?? '').toLowerCase();
        if (status === 'completed') return 'ok';
        if (['canceled', 'cancelled', 'failed', 'expired'].includes(status)) return 'critical';
        return status === 'created' ? 'neutral' : 'info';
    }

    // ---------------------------------------------------------------------
    // Schedule
    // ---------------------------------------------------------------------

    /** Minutes the order holds the driver for: what the board and its conflict check use. */
    get duration() {
        return Number(this.order?.estimated_duration) || 60;
    }

    get savedAt() {
        return dateOf(this.order?.scheduled_at);
    }

    get scheduledAt() {
        return this.draftAt ?? this.savedAt;
    }

    get endsAt() {
        return this.scheduledAt ? addMinutes(this.scheduledAt, this.duration) : null;
    }

    /** A Date whose local fields are the time on the board's clock. */
    clock(date) {
        return date ? toWallClock(date, this.timeZone) : null;
    }

    time(date) {
        const clock = this.clock(date);
        return clock ? formatDate(clock, 'HH:mm') : '';
    }

    /** "Mon, Dec 14" */
    get dayLabel() {
        const clock = this.clock(this.scheduledAt);
        return clock ? formatDate(clock, 'EEE, MMM d') : '';
    }

    /** "17:00 – 18:00" */
    get slotLabel() {
        return this.scheduledAt ? `${this.time(this.scheduledAt)} – ${this.time(this.endsAt)}` : '';
    }

    get whenText() {
        return this.scheduledAt ? `${this.dayLabel} · ${this.slotLabel}` : '';
    }

    get inputKey() {
        return `${this.revision}:${this.savedAt?.getTime() ?? 'none'}`;
    }

    /** "in 3 hours", "2 days ago" */
    get relativeLabel() {
        return this.scheduledAt ? formatDistanceToNowStrict(this.scheduledAt, { addSuffix: true }) : '';
    }

    get isPast() {
        return Boolean(this.scheduledAt && this.scheduledAt < new Date() && this.order?.status === 'created');
    }

    get windowStart() {
        return dateOf(this.order?.time_window_start);
    }

    get windowEnd() {
        return dateOf(this.order?.time_window_end);
    }

    /** The delivery window, "09:00 – 12:00", with its day when that is not the scheduled day. */
    get windowLabel() {
        const { windowStart: start, windowEnd: end } = this;
        if (!start && !end) {
            return '';
        }
        const anchor = start ?? end;
        const sameDay = this.scheduledAt && isSameDay(this.clock(anchor), this.clock(this.scheduledAt));
        const day = sameDay ? '' : `${formatDate(this.clock(anchor), 'EEE, MMM d')} · `;
        return `${day}${[this.time(start), this.time(end)].filter(Boolean).join(' – ')}`;
    }

    /** Whether the slot runs outside the delivery window. */
    get isOutsideWindow() {
        const { scheduledAt, endsAt, windowStart, windowEnd } = this;
        if (!scheduledAt) {
            return false;
        }
        return Boolean((windowStart && scheduledAt < windowStart) || (windowEnd && endsAt > windowEnd));
    }

    // ---------------------------------------------------------------------
    // Assignment
    // ---------------------------------------------------------------------

    get drivers() {
        const drivers = this.args.drivers ?? [];
        const current = this.savedDriver;
        return current && !drivers.some((driver) => driver.id === current.id) ? [current, ...drivers] : drivers;
    }

    get savedDriver() {
        const id = this.order?.driver_assigned_uuid;
        if (!id) {
            return null;
        }
        return (this.args.drivers ?? []).find((driver) => driver.id === id) ?? this.order?.driver_assigned ?? null;
    }

    get driver() {
        return this.draftDriver !== undefined ? this.draftDriver : this.savedDriver;
    }

    get driverName() {
        return this.driver?.name || (this.driver ? null : this.order?.driver_name) || null;
    }

    get driverInitials() {
        return initialsOf(this.driverName ?? '');
    }

    get vehicleName() {
        const order = this.order;
        if (this.draftDriver === undefined && order?.vehicle_assigned) {
            return order.vehicle_assigned.displayName || order.vehicle_assigned.plate_number || null;
        }
        const vehicle = this.driver?.vehicle;
        return vehicle?.get?.('displayName') || vehicle?.displayName || this.driver?.vehicle_name || null;
    }

    /** "3 of 10 today" — the driver's orders on the scheduled day. */
    get driverLoad() {
        const driver = this.driver;
        if (!driver || !this.scheduledAt) {
            return '';
        }
        const day = this.clock(this.scheduledAt);
        const count = this.store
            .peekAll('order')
            .filter((order) => order.driver_assigned_uuid === driver.id && order.id !== this.order?.id && isOpen(order))
            .filter((order) => {
                const at = dateOf(order.scheduled_at);
                return at && isSameDay(this.clock(at), day);
            }).length;
        return this.intl.t('scheduler.order-sheet.driver-load', { count: count + 1, capacity: driver.max_daily_orders ?? 10 });
    }

    /** The driver's other orders the slot overlaps. */
    get conflicts() {
        const driver = this.driver;
        if (!driver || !this.scheduledAt) {
            return [];
        }
        return this.scheduling.checkConflicts(driver.id, this.scheduledAt, this.endsAt, this.order?.id);
    }

    get conflictLabel() {
        return this.conflicts.map((order) => `${order.tracking || order.public_id} ${this.time(dateOf(order.scheduled_at))}`).join(', ');
    }

    // ---------------------------------------------------------------------
    // Route and payload
    // ---------------------------------------------------------------------

    get stops() {
        const payload = this.order?.payload;
        if (!payload) {
            return [];
        }
        const waypoints = payload.waypoints?.toArray?.() ?? payload.waypoints ?? [];
        const list = waypoints.length ? waypoints.map((stop) => ({ stop, kind: 'stop' })) : [];
        if (!list.length) {
            if (payload.pickup) list.push({ stop: payload.pickup, kind: 'pickup' });
            if (payload.dropoff) list.push({ stop: payload.dropoff, kind: 'dropoff' });
        } else {
            list[0].kind = 'pickup';
            list[list.length - 1].kind = 'dropoff';
        }
        return list
            .map(({ stop, kind }, index) => {
                const name = stopName(stop);
                return {
                    key: `${kind}-${index}`,
                    kind,
                    label: this.intl.t(`scheduler.order-sheet.stop-${kind}`, { number: index + 1 }),
                    name: name ?? this.intl.t('scheduler.order-sheet.no-address'),
                    address: stopAddress(stop, name),
                    done: Boolean(stop?.complete),
                };
            })
            .filter(Boolean);
    }

    /** "12.4 km · 35 min" */
    get routeSummary() {
        const order = this.order;
        const parts = [];
        const meters = Number(order?.distance);
        const seconds = Number(order?.time);
        if (meters > 0) {
            parts.push(meters >= 1000 ? `${(meters / 1000).toFixed(1)} km` : `${Math.round(meters)} m`);
        }
        if (seconds > 0) {
            const minutes = Math.round(seconds / 60);
            parts.push(minutes >= 60 ? `${Math.floor(minutes / 60)} h ${minutes % 60} min` : `${minutes} min`);
        }
        return parts.join(' · ');
    }

    get customerName() {
        return this.order?.customer?.name || this.order?.customer_name || null;
    }

    get customerContact() {
        const customer = this.order?.customer;
        return [customer?.phone, customer?.email].filter(Boolean).join(' · ');
    }

    get facilitatorName() {
        return this.order?.facilitator?.name || this.order?.facilitator_name || null;
    }

    get itemCount() {
        const payload = this.order?.payload;
        const entities = payload?.entities?.length ?? 0;
        return entities || payload?.entities_count || this.order?.total_entities || 0;
    }

    get cod() {
        const payload = this.order?.payload;
        return payload?.cod_amount ? [payload.cod_amount, payload.cod_currency].filter(Boolean).join(' ') : null;
    }

    get requirements() {
        const order = this.order;
        const list = [];
        if (order?.pod_required) {
            list.push(this.intl.t('scheduler.order-sheet.pod', { method: humanizeStatus(order.pod_method) || '' }).trim());
        }
        if (order?.required_vehicle_type) {
            list.push(order.required_vehicle_type.split(',').map(humanizeStatus).join(', '));
        }
        const skills = Array.isArray(order?.required_skills) ? order.required_skills : [];
        list.push(...skills.map((skill) => humanizeStatus(skill?.name ?? skill)));
        return list.filter(Boolean).join(' · ');
    }

    // ---------------------------------------------------------------------
    // Draft
    // ---------------------------------------------------------------------

    get isDirty() {
        const movedTime = this.draftAt && (!this.savedAt || this.draftAt.getTime() !== this.savedAt.getTime());
        const movedDriver = this.draftDriver !== undefined && (this.draftDriver?.id ?? null) !== (this.savedDriver?.id ?? null);
        return Boolean(movedTime || movedDriver);
    }

    get canSave() {
        return this.isDirty && Boolean(this.scheduledAt) && !this.save.isRunning;
    }

    @action pickTime(instant) {
        if (instant instanceof Date && isValid(instant)) {
            this.draftAt = instant;
        }
    }

    @action pickDriver(event) {
        const id = event?.target?.value || null;
        this.draftDriver = id ? (this.drivers.find((driver) => driver.id === id) ?? null) : null;
    }

    @action discard() {
        this.draftAt = null;
        this.draftDriver = undefined;
        this.revision += 1;
    }

    @task *save() {
        const order = this.order;
        const at = this.scheduledAt;
        const driverId = this.driver?.id ?? null;
        if (!order || !at) {
            return;
        }
        const result = yield this.scheduling.assignOrder(order, driverId, at);
        if (result?.hasConflict) {
            this.args.onConflict?.(order, driverId, at, result.conflicts);
            this.discard();
            return;
        }
        if (result?.error) {
            return;
        }
        this.discard();
        this.notifications.success(this.intl.t('scheduler.success-message', { orderId: this.title, orderAt: `${this.dayLabel} ${this.time(at)}` }));
        this.args.onSaved?.(order);
    }

    @task *unschedule() {
        const order = this.order;
        yield this.scheduling.unscheduleOrder(order);
        try {
            if (order.hasDirtyAttributes) {
                yield order.save();
            }
            this.discard();
            this.notifications.info(this.intl.t('scheduler.info-message', { orderId: this.title }));
            this.args.onSaved?.(order);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action unassign() {
        this.orderActions.unassignDriver(this.order);
    }

    @action cancelOrder() {
        this.orderActions.cancel(this.order);
    }

    @action dispatch() {
        this.orderActions.dispatch(this.order);
    }

    get canCancel() {
        return this.abilities.can('fleet-ops cancel order') && !this.hasEnded;
    }

    get canDispatch() {
        return this.abilities.can('fleet-ops dispatch order') && this.orderActions.canQuickDispatch(this.order);
    }

    @action openOrder() {
        const order = this.order;
        this.args.onClose?.();
        this.orderActions.transition.view(order);
    }
}
