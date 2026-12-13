import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/** The fixes each reason code (UnassignedReasons::MESSAGES) offers, in order. */
const FIXES = {
    missing_required_skills: ['skill', 'vehicle'],
    no_matching_driver: ['skill', 'window', 'vehicle'],
    not_feasible: ['window', 'vehicle'],
    capacity_exceeded: ['vehicle'],
    max_tasks_exceeded: ['vehicle'],
    no_available_vehicle: ['vehicle', 'start'],
    no_available_driver: ['vehicle'],
    no_vehicle_assigned: ['vehicle'],
    invalid_order: ['order'],
    invalid_task: ['order'],
    not_placed: ['vehicle'],
};

function skillNames(skills) {
    if (!Array.isArray(skills)) return [];
    return skills.map((skill) => (typeof skill === 'string' ? skill : (skill?.name ?? skill?.key ?? ''))).filter(Boolean);
}

function hhmm(value) {
    if (!value) return null;
    const date = new Date(value);
    if (isNaN(date.getTime())) return null;
    return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
}

/** A clock time moved by minutes, kept within the day. */
function shift(clock, minutes) {
    const [h, m] = clock.split(':').map(Number);
    const total = Math.min(Math.max(h * 60 + m + minutes, 0), 23 * 60 + 59);
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}

/**
 * Orchestrator::UnplacedPanel
 *
 * Review's "Couldn't place N" card over the map (O3): each order the engine
 * left out with its reason (`unassigned_reasons`), the fix that reason allows
 * with what exists already, a re-run on just those, and each one draggable
 * onto a route to place it by hand.
 *
 * Fixes per reason: a skill no driver has → give a driver the skill (the
 * driver's `skills`) and plan the order again; a window it can't be reached
 * in → widen the order's window and plan it again; no room or no vehicle →
 * Resources, to add a vehicle (or pick where routes start); data the engine
 * lacks → the order itself. There is no endpoint to split an order, so no Split.
 *
 * @arg items      - [{ id, order, tracking, address, reason, message, window, weight }]
 * @arg drivers    - [{ id, name, inRun, skills }] for the skill fix, the run's first
 * @arg isRunning
 * @arg onRerun() / onRerunOne(orderIds)
 * @arg onGiveSkill(orderIds, driverId, skills) / onWidenWindow(orderId, start, end)
 * @arg onOpenResources(highlight) / onOpenOrder(orderId)
 * @arg onDragStart(order, event)
 */
export default class OrchestratorUnplacedPanelComponent extends Component {
    @tracked collapsed = false;
    /** The fix being filled in: { id, kind } */
    @tracked open = null;
    @tracked driverId = null;
    @tracked windowStart = '';
    @tracked windowEnd = '';

    get entries() {
        const open = this.open;
        return (this.args.items ?? []).map((item) => {
            const skills = skillNames(item.order?.required_skills);
            const hasWindow = Boolean(item.order?.time_window_start || item.order?.time_window_end);
            const fixes = (FIXES[item.reason] ?? ['vehicle']).filter((kind) => {
                if (kind === 'skill') return skills.length > 0;
                if (kind === 'window') return hasWindow;
                return true;
            });
            return {
                ...item,
                skills,
                fixes: fixes.map((kind) => ({ kind, active: open?.id === item.id && open?.kind === kind })),
                editing: open?.id === item.id ? open.kind : null,
            };
        });
    }

    /** Drivers for the skill fix, those without every needed skill; the run's first. */
    @action driversFor(entry) {
        return (this.args.drivers ?? []).filter((driver) => !entry.skills.every((skill) => (driver.skills ?? []).includes(skill)));
    }

    @action toggle() {
        this.collapsed = !this.collapsed;
    }

    @action dragStart(item, event) {
        if (item.order) this.args.onDragStart?.(item.order, event);
    }

    /** A fix chosen: Resources and the order open at once; skill and window ask first. */
    @action chooseFix(entry, kind) {
        if (kind === 'vehicle' || kind === 'start') {
            return this.args.onOpenResources?.(kind === 'start' ? 'start' : 'vehicles');
        }
        if (kind === 'order') {
            return this.args.onOpenOrder?.(entry.id);
        }
        if (this.open?.id === entry.id && this.open?.kind === kind) {
            this.open = null;
            return;
        }
        this.open = { id: entry.id, kind };
        if (kind === 'skill') {
            this.driverId = this.driversFor(entry)[0]?.id ?? null;
        } else if (kind === 'window') {
            const start = hhmm(entry.order?.time_window_start) ?? '09:00';
            const end = hhmm(entry.order?.time_window_end) ?? '17:00';
            this.windowStart = shift(start, -60);
            this.windowEnd = shift(end, 60);
        }
    }

    @action cancelFix() {
        this.open = null;
    }

    @action setDriver(event) {
        this.driverId = event.target.value || null;
    }

    @action setWindowStart(event) {
        this.windowStart = event.target.value;
    }

    @action setWindowEnd(event) {
        this.windowEnd = event.target.value;
    }

    @action async applySkill(entry) {
        if (!this.driverId) return;
        this.open = null;
        await this.args.onGiveSkill?.([entry.id], this.driverId, entry.skills);
    }

    @action async applyWindow(entry) {
        if (!this.windowStart || !this.windowEnd) return;
        this.open = null;
        await this.args.onWidenWindow?.(entry.id, this.windowStart, this.windowEnd);
    }

    @action rerunOne(entry) {
        return this.args.onRerunOne?.([entry.id]);
    }
}
