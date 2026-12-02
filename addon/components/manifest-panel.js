import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { A } from '@ember/array';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';

const DONE = ['completed', 'skipped'];

/** The message and code of a refusal the internal API answered (`rawError`). */
function refusalOf(error) {
    if (!error) return { message: null, code: null };
    if (error instanceof Error) return { message: error.message, code: null };
    const message = typeof error.error === 'string' ? error.error : Array.isArray(error.errors) ? error.errors[0] : (error.message ?? null);
    return { message, code: error.code ?? null };
}

/**
 * One driver's route (manifest) for dispatch: its waypoints in order, the proposals the
 * driver sent for approval, and its history.
 *
 * Waypoints: role or kind, status, arrival estimate, window, locks. Drag the ones still to
 * do into a new order (the waypoint the driver is at only after "Move anyway"), lock or
 * unlock each, add a stop of no order (fuel, break, depot, other) and remove one. Re-optimise
 * asks the organisation's engine for a proposal and shows it before and after; Apply stores it.
 * Every change is sent with the revision the panel read, so a route the driver changed in
 * the meantime is read again instead of overwritten.
 *
 * Proposals: Approve or Decline (with a reason the driver sees).
 * History: every change, newest first, with a one-click Revert on the driver's.
 *
 * Args: @manifestId, @liveTick (bumped by the board on `manifest.changed`), @onClose, @onChanged.
 */
export default class ManifestPanelComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked manifest = null;
    @tracked stops = [];
    @tracked proposals = [];
    @tracked settings = {};
    @tracked tab = 'waypoints';
    @tracked openStops = A([]);
    @tracked events = [];
    @tracked eventsMeta = null;
    @tracked optimisation = null;
    @tracked addingStop = false;
    @tracked newStop = { kind: 'fuel', place: null, label: '', minutes: '', after: '' };
    @tracked declining = null;
    @tracked declineReason = '';
    @tracked arrivedMove = null;
    @tracked error = false;
    @tracked movedIds = [];
    @tracked movedBy = null;

    kinds = ['fuel', 'break', 'depot', 'custom'];
    tabs = ['waypoints', 'proposals', 'history'];

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get doneStops() {
        return this.stops.filter((stop) => DONE.includes(stop.status));
    }

    get revision() {
        return this.manifest?.revision;
    }

    get proposalCount() {
        return this.proposals.length;
    }

    get closed() {
        return ['cancelled', 'canceled'].includes(this.manifest?.status);
    }

    get usesVroom() {
        return this.settings?.optimisation_engine === 'vroom';
    }

    get lockedCount() {
        return this.openStops.filter((stop) => stop.locked).length;
    }

    /** After a refused change (`revision_changed`): who moved the waypoints that moved (s233 state 4). */
    get movedLabel() {
        const by = this.movedBy;
        if (by === 'driver') {
            const name = (this.manifest?.driver?.name ?? '').split(' ')[0];
            return name ? this.intl.t('manifest-panel.moved-by', { name }) : this.intl.t('manifest-panel.moved');
        }
        if (by === 'dispatch') return this.intl.t('manifest-panel.moved-by', { name: this.intl.t('manifest-panel.by.dispatch') });
        return this.intl.t('manifest-panel.moved');
    }

    @action wasMoved(stop) {
        return this.movedIds.includes(stop.id);
    }

    /** "10:47 · waiting 17 min" */
    @action proposedAt(proposal) {
        if (!proposal?.created_at) return '';
        const created = new Date(proposal.created_at);
        if (isNaN(created)) return '';
        const waited = Math.max(0, Math.round((Date.now() - created.getTime()) / 1000));
        return this.intl.t('manifest-panel.proposals.waiting', { time: format(created, 'HH:mm'), wait: this.durationOf(waited) });
    }

    get afterOptions() {
        return this.openStops.map((stop) => ({ id: stop.id, label: `${stop.sequence}. ${stop.name}` }));
    }

    /* -- Loading ------------------------------------------------------------------- */

    @task({ restartable: true }) *load() {
        try {
            const plan = yield this.fetch.get(`fleet-ops/manifests/${this.args.manifestId}/plan`);
            this.apply(plan);
            this.error = false;
        } catch (error) {
            this.error = true;
        }
        if (this.tab === 'history') {
            yield this.loadEvents.perform(1);
        }
    }

    @task({ restartable: true }) *loadEvents(page = 1) {
        try {
            const response = yield this.fetch.get(`fleet-ops/manifests/${this.args.manifestId}/events`, { page, limit: 25 });
            this.events = page > 1 ? [...this.events, ...(response?.events ?? [])] : (response?.events ?? []);
            this.eventsMeta = response?.meta ?? null;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    apply(plan) {
        if (!plan?.manifest) return;
        this.manifest = plan.manifest;
        this.stops = plan.stops ?? [];
        this.proposals = plan.proposals ?? [];
        this.settings = plan.settings ?? {};
        this.openStops = A(this.stops.filter((stop) => !DONE.includes(stop.status)));
    }

    changed(plan) {
        this.apply(plan);
        if (typeof this.args.onChanged === 'function') {
            this.args.onChanged(plan);
        }
        if (this.tab === 'history') {
            this.loadEvents.perform(1);
        }
    }

    /** A refusal: said, and a route that moved on is read again, with what moved marked. */
    refused(error) {
        const { message, code } = refusalOf(error);
        if (code === 'revision_changed') {
            this.notifications.warning(this.intl.t('manifest-panel.revision-changed'));
            this.rereadAfterConflict.perform();
            return code;
        }
        this.notifications.error(message ?? this.intl.t('manifest-panel.failed'));
        return code;
    }

    /** Re-read the route someone else changed, and mark the waypoints whose place changed. */
    @task({ restartable: true }) *rereadAfterConflict() {
        const before = this.stops.filter((stop) => !DONE.includes(stop.status)).map((stop) => stop.id);
        yield this.load.perform();
        const after = this.openStops.map((stop) => stop.id);
        const beforeOrder = before.filter((id) => after.includes(id));
        const afterOrder = after.filter((id) => before.includes(id));
        this.movedIds = afterOrder.filter((id, index) => beforeOrder[index] !== id);
        this.movedBy = null;
        if (this.movedIds.length) {
            try {
                const response = yield this.fetch.get(`fleet-ops/manifests/${this.args.manifestId}/events`, { page: 1, limit: 1 });
                this.movedBy = response?.events?.[0]?.by ?? null;
            } catch {
                this.movedBy = null;
            }
        }
    }

    @action didChangeManifest() {
        this.movedIds = [];
        this.optimisation = null;
        this.resetAddStop();
        this.declining = null;
        this.arrivedMove = null;
        this.load.perform();
    }

    @action didLiveTick() {
        if (!this.save.isRunning) {
            this.load.perform();
        }
    }

    @action setTab(tab) {
        this.tab = tab;
        if (tab === 'history') {
            this.loadEvents.perform(1);
        }
    }

    @action close() {
        if (typeof this.args.onClose === 'function') {
            this.args.onClose();
        }
    }

    /* -- Reordering ---------------------------------------------------------------- */

    @action reorder({ sourceList, sourceIndex, targetList, targetIndex }) {
        if (sourceList === targetList && sourceIndex === targetIndex) return;
        const before = this.openStops.map((stop) => stop.id);
        const item = sourceList.objectAt(sourceIndex);
        sourceList.removeAt(sourceIndex);
        targetList.insertAt(targetIndex, item);
        const ids = this.openStops.map((stop) => stop.id);
        if (ids.join() === before.join()) return;

        this.movedIds = [];
        const arrived = this.stops.find((stop) => stop.status === 'arrived');
        const arrivedMoved = arrived && ids.indexOf(arrived.id) !== before.indexOf(arrived.id);
        if (arrivedMoved) {
            // The driver is at it: said first, moved only when dispatch says so. The list stays
            // as it is, with the move shown as a dashed row under the waypoint (s233 state 5).
            const index = ids.indexOf(arrived.id);
            const after = index > 0 ? this.openStops.find((stop) => stop.id === ids[index - 1]) : null;
            this.arrivedMove = { ids, id: arrived.id, name: arrived.name, after: after?.name ?? null };
            this.openStops = A(this.stops.filter((stop) => !DONE.includes(stop.status)));
            return;
        }
        this.save.perform(ids);
    }

    @action confirmArrivedMove() {
        const move = this.arrivedMove;
        this.arrivedMove = null;
        if (move) this.save.perform(move.ids, { allow_arrived: true });
    }

    @action cancelArrivedMove() {
        this.arrivedMove = null;
        this.openStops = A(this.stops.filter((stop) => !DONE.includes(stop.status)));
    }

    @task({ enqueue: true }) *save(ids, extra = {}) {
        try {
            const plan = yield this.fetch.post(
                `fleet-ops/manifests/${this.args.manifestId}/sequence`,
                { stop_ids: ids, revision: this.revision, source: 'manual', ...extra },
                { rawError: true }
            );
            this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.saved'));
        } catch (error) {
            this.refused(error);
            this.openStops = A(this.stops.filter((stop) => !DONE.includes(stop.status)));
        }
    }

    @task *toggleLock(stop) {
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifests/${this.args.manifestId}/stops/${stop.id}/lock`, { locked: !stop.locked, revision: this.revision }, { rawError: true });
            this.changed(plan);
        } catch (error) {
            this.refused(error);
        }
    }

    /* -- Re-optimise --------------------------------------------------------------- */

    @task *optimise() {
        try {
            this.optimisation = yield this.fetch.post(`fleet-ops/manifests/${this.args.manifestId}/optimize?dry_run=1`, { objective: 'time' }, { rawError: true });
        } catch (error) {
            this.refused(error);
        }
    }

    get optimisationMoves() {
        return (this.optimisation?.stops ?? []).filter((row) => row.from_sequence !== row.to_sequence);
    }

    @task *applyOptimisation() {
        const proposal = this.optimisation;
        if (!proposal || proposal.unchanged) {
            this.optimisation = null;
            return;
        }
        try {
            const plan = yield this.fetch.post(
                `fleet-ops/manifests/${this.args.manifestId}/sequence`,
                { stop_ids: proposal.stops.map((row) => row.id), revision: proposal.revision, source: 'optimise', proposal_token: proposal.proposal_token },
                { rawError: true }
            );
            this.optimisation = null;
            this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.optimised'));
        } catch (error) {
            if (this.refused(error) === 'revision_changed') this.optimisation = null;
        }
    }

    @action dismissOptimisation() {
        this.optimisation = null;
    }

    /* -- Adding and removing waypoints ------------------------------------------------- */

    /** A fresh, empty add-a-waypoint form. */
    resetAddStop() {
        this.addingStop = false;
        this.newStop = { kind: 'fuel', place: null, label: '', minutes: '', after: '' };
    }

    @action openAddStop() {
        this.resetAddStop();
        this.addingStop = true;
    }

    /** Cancel: the form closes and forgets what was typed. */
    @action cancelAddStop() {
        this.resetAddStop();
    }

    /** Enter in a field adds the waypoint, as the Add waypoint button does. */
    @action submitAddStop(event) {
        event?.preventDefault?.();
        if (!this.addStop.isRunning) {
            this.addStop.perform();
        }
    }

    @action setNewStop(key, eventOrValue) {
        const value = eventOrValue?.target ? eventOrValue.target.value : eventOrValue;
        this.newStop = { ...this.newStop, [key]: value };
    }

    @task *addStop() {
        const { kind, place, label, minutes, after } = this.newStop;
        if (!place) {
            this.notifications.warning(this.intl.t('manifest-panel.add.place-required'));
            return;
        }
        const body = { kind, place: place.public_id ?? place.id, label: label || undefined };
        if (minutes !== '' && minutes !== null && !isNaN(Number(minutes))) body.planned_duration_s = Math.round(Number(minutes) * 60);
        if (after) body.after_stop_id = after;
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifests/${this.args.manifestId}/stops`, body, { rawError: true });
            this.resetAddStop();
            this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.add.added'));
        } catch (error) {
            this.refused(error);
        }
    }

    @task *removeStop(stop) {
        try {
            const plan = yield this.fetch.delete(`fleet-ops/manifests/${this.args.manifestId}/stops/${stop.id}`, {}, { rawError: true });
            if (plan?.deleted) {
                this.close();
                if (typeof this.args.onChanged === 'function') this.args.onChanged();
                return;
            }
            this.changed(plan);
        } catch (error) {
            this.refused(error);
        }
    }

    /* -- Proposals ----------------------------------------------------------------- */

    @task *approve(proposal) {
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifest-proposals/${proposal.id}/approve`, {}, { rawError: true });
            this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.proposals.approved'));
        } catch (error) {
            this.refused(error);
            this.load.perform();
        }
    }

    @action startDecline(proposal) {
        this.declining = proposal.id;
        this.declineReason = '';
    }

    @action cancelDecline() {
        this.declining = null;
    }

    @action setDeclineReason(event) {
        this.declineReason = event.target.value;
    }

    @task *decline(proposal) {
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifest-proposals/${proposal.id}/decline`, { reason: this.declineReason || undefined }, { rawError: true });
            this.declining = null;
            if (plan?.manifest) this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.proposals.declined'));
        } catch (error) {
            this.refused(error);
            this.load.perform();
        }
    }

    /* -- History ------------------------------------------------------------------- */

    get hasMoreEvents() {
        return this.eventsMeta && this.eventsMeta.current_page < this.eventsMeta.last_page;
    }

    @action loadMoreEvents() {
        this.loadEvents.perform((this.eventsMeta?.current_page ?? 1) + 1);
    }

    @task *revert(event) {
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifest-events/${event.id}/revert`, {}, { rawError: true });
            this.changed(plan);
            this.notifications.success(this.intl.t('manifest-panel.history.reverted'));
        } catch (error) {
            this.refused(error);
        }
    }

    /* -- Words --------------------------------------------------------------------- */

    @action roleOf(stop) {
        if (stop.kind && stop.kind !== 'order_point') return this.intl.t(`manifest-panel.kind.${stop.kind}`);
        return this.intl.t(`manifest-panel.role.${stop.role ?? 'waypoint'}`);
    }

    @action durationOf(seconds) {
        if (seconds === null || seconds === undefined) return '—';
        const minutes = Math.round(Math.abs(seconds) / 60);
        const h = Math.floor(minutes / 60);
        const m = minutes % 60;
        return `${seconds < 0 ? '−' : ''}${h ? `${h} h ` : ''}${m} min`;
    }

    @action distanceOf(metres) {
        if (metres === null || metres === undefined) return '—';
        return `${metres < 0 ? '−' : ''}${(Math.abs(metres) / 1000).toFixed(1)} km`;
    }
}
