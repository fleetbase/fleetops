import OrderFormDetailsComponent from './details';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { rawTimeout, task } from 'ember-concurrency';
import { format, isToday, isValid } from 'date-fns';
import { moveToDay, timeOnDay } from '../../../utils/route-plan';
import { pointOf } from '../../../utils/map-in-view';
import { itemTotals } from '../../../utils/item-quantity';
import { driverSkills } from '../../../utils/fleet-ops-options';
import { driverRow } from '../../../utils/assign-candidates';
import { initials } from '../../../utils/order-dispatch';

const CANDIDATES = 3;
/** Asked for, so those who fit can go first. */
const ASKED = 10;
const SETTLE_MS = 400;

export function clock(value) {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? format(date, 'HH:mm') : '';
}

/**
 * F1 · Who takes it, and when: the nearest drivers, the vehicle and whether the load fits it;
 * then the dispatch time, the delivery window and the rules a driver must meet.
 *
 * `@section`, `@onToggle(section)`: which of its two sections is open. `@startsAt`: the first stop.
 * Of an order being edited: `@was`, its changes by their key, and `@scheduleLock`, why its times stay.
 */
export default class OrderFormCanvasScheduleComponent extends OrderFormDetailsComponent {
    @service store;
    @service notifications;
    @service carrierDispatch;
    @tracked rows = [];
    @tracked capacity = null;
    @tracked isChoosing = false;

    wasOf(keys) {
        const { was } = this.args;
        return was ? keys.map((key) => was[key]).filter(Boolean) : [];
    }

    get driverWas() {
        return this.wasOf(['driver', 'vehicle']);
    }

    get scheduleWas() {
        return this.wasOf(['schedule', 'window', 'skills', 'vehicle_type', 'priority']);
    }

    get driver() {
        return this.args.resource.driver_assigned ?? null;
    }

    get vehicle() {
        return this.args.resource.vehicle_assigned ?? null;
    }

    vehicleName(vehicle) {
        return vehicle?.displayName ?? vehicle?.display_name ?? vehicle?.plate_number ?? null;
    }

    /** The carrier chosen for the order instead of a driver of one's own. */
    get carrier() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get driverLine() {
        if (this.carrier) {
            return `${this.carrier.carrierName} · ${this.carrier.serviceName}`;
        }
        return [this.driver?.name, this.vehicleName(this.vehicle)].filter(Boolean).join(' · ') || 'No driver yet';
    }

    /** The nearest who are free and fit come first; the one chosen is always among them. */
    get candidates() {
        const chosenId = this.driver?.id;
        const rank = (row) => (row.id === chosenId ? 0 : row.isFree && row.canDo ? 1 : row.canDo && !row.isQuiet ? 2 : 3);
        return this.rows
            .map((row, index) => ({ row, index }))
            .sort((a, b) => rank(a.row) - rank(b.row) || a.index - b.index)
            .slice(0, CANDIDATES)
            .map(({ row }) => ({
                ...row,
                initials: initials(row.name),
                skillsLine: row.skills.join(', '),
                away: row.isQuiet || !row.short ? row.short : `${row.short} away`,
                isChosen: row.id === chosenId,
            }));
    }

    /** What does not fit about the one chosen. It is said, not refused. */
    get misfit() {
        return this.rows.find(({ id }) => id === this.driver?.id)?.problems.join(' ') || null;
    }

    /** What decides who is close and who fits: asked again when any of it changes. */
    get search() {
        const { resource, startsAt } = this.args;
        const point = pointOf(startsAt);
        // With several stops the first has a window of its own; the order's is for the delivery.
        const first = [...(resource.payload?.waypoints ?? [])][0];
        const at = (value) => (value ? new Date(value).toISOString() : null);
        const known = {
            latitude: point?.lat,
            longitude: point?.lng,
            vehicle_types: resource.required_vehicle_type,
            skills: [...(resource.required_skills ?? [])].map((skill) => skill?.value ?? skill).join(','),
            weight_kg: itemTotals(resource.payload?.entities).kg,
            window_start: at(first?.time_window_start),
            window_end: at(first?.time_window_end),
            include: resource.driver_assigned?.id,
        };
        // Only what is known goes along: a blank would be sent as a word.
        return Object.fromEntries(Object.entries(known).filter(([, value]) => value));
    }

    get searchKey() {
        return JSON.stringify(this.search);
    }

    @task({ restartable: true }) *findDrivers() {
        if (this.rows.length) {
            yield rawTimeout(SETTLE_MS);
        }
        try {
            const { needs, candidates } = yield this.fetch.get('orders/draft-candidates', { ...this.search, limit: ASKED });
            this.rows = candidates.map((candidate) => driverRow(candidate, needs));
        } catch {
            this.rows = [];
        }
    }

    @task({ restartable: true }) *takeCandidate({ id }) {
        try {
            this.chooseDriver(this.store.peekRecord('driver', id) ?? (yield this.store.findRecord('driver', id)));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action chooseDriver(driver) {
        this.isChoosing = false;
        if (!driver) {
            this.clearDriver();
            return;
        }
        // one's own driver takes it: no carrier
        this.carrierDispatch.choose(this.args.resource, null);
        this.selectDriver.perform(driver);
    }

    @action clearDriver() {
        this.isChoosing = false;
        this.args.resource.set('driver_assigned', null);
        this.args.resource.set('vehicle_assigned', null);
    }

    @action setVehicle(vehicle) {
        this.args.resource.set('vehicle_assigned', vehicle ?? null);
    }

    @action toggleChoosing() {
        this.isChoosing = !this.isChoosing;
    }

    /** The list has only some of a vehicle; what it can carry is asked for when it is missing. */
    @task({ restartable: true }) *findCapacity() {
        const { vehicle } = this;
        this.capacity = null;
        if (!vehicle?.id || Number(vehicle.payload_capacity) > 0) {
            return;
        }
        try {
            const full = yield this.store.findRecord('vehicle', vehicle.id, { reload: true });
            this.capacity = Number(full?.payload_capacity) || null;
        } catch {
            // The meter says the limit is not known.
        }
    }

    /** What the items weigh, with what the vehicle has on board, against what it carries. */
    get load() {
        const { vehicle, driver } = this;
        const row = this.rows.find((entry) => entry.id === driver?.id && entry.vehicle?.id === vehicle?.id);
        const own = itemTotals(this.args.resource.payload?.entities).kg || 0;
        const onBoard = row?.carrying ?? 0;
        const kg = own + onBoard;
        const limit = Number(row?.vehicle?.capacity_kg) || Number(vehicle?.payload_capacity) || this.capacity || 0;
        const said = `${Number(kg.toFixed(1)).toLocaleString()}`;
        if (!limit) {
            return { hasLimit: false, line: `${said} kg`, verdict: this.findCapacity.isRunning ? '' : 'No load limit set for this vehicle' };
        }
        const isOver = kg > limit;
        const more = onBoard ? `, ${Number(onBoard.toFixed(1)).toLocaleString()} kg on board already` : '';
        return {
            hasLimit: true,
            line: `${said} of ${limit.toLocaleString()} kg${more}`,
            percent: Math.min(100, Math.round((kg / limit) * 100)),
            isOver,
            verdict: isOver ? 'too heavy' : own ? 'fits' : 'no weights yet',
        };
    }

    // Schedule and rules

    get day() {
        return this.args.resource.scheduled_at ?? new Date();
    }

    get earliest() {
        return clock(this.args.resource.time_window_start);
    }

    get latest() {
        return clock(this.args.resource.time_window_end);
    }

    get scheduleLine() {
        const { scheduled_at: scheduled, required_skills: skills } = this.args.resource;
        const date = scheduled ? new Date(scheduled) : null;
        const when = date && isValid(date) ? format(date, isToday(date) ? "'Today' HH:mm" : 'd MMM HH:mm') : this.args.isDispatched ? 'Now' : null;
        const window = this.earliest || this.latest ? `${this.earliest || '…'}–${this.latest || '…'}` : null;
        const skill = [...(skills ?? [])][0];
        return [when, window, skill ? (driverSkills.find(({ value }) => value === (skill.value ?? skill))?.label ?? null) : null].filter(Boolean).join(' · ') || 'Not set';
    }

    /** The typed times stay the times they were, on the new day. */
    @action setScheduledAt(value) {
        super.setScheduledAt(value);
        if (!value) {
            return;
        }
        const { resource } = this.args;
        for (const record of [resource, ...(resource.payload?.waypoints ?? [])]) {
            for (const key of ['time_window_start', 'time_window_end']) {
                if (record[key]) {
                    record.set(key, moveToDay(record[key], value));
                }
            }
        }
    }

    @action setTimeWindow(field, { target }) {
        this.args.resource.set(field, timeOnDay(target.value, this.day));
    }
}
