import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { format as formatDate } from 'date-fns';

const FILTERS = ['all', 'committed', 'draft'];

function clock(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    return isNaN(date.getTime()) ? '' : formatDate(date, 'HH:mm');
}

/** Metres as "12.3 km". */
function km(metres) {
    return metres ? `${(metres / 1000).toFixed(1)} km` : '';
}

/** Seconds as "2h 13m" or "45m". */
function hm(seconds) {
    if (!seconds) return '';
    const minutes = Math.round(seconds / 60);
    return minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m` : `${minutes}m`;
}

/** "Ken Driver" → "KD". */
function initials(name) {
    return String(name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

/** How many routes a run card lists before "+n more". */
const ROUTES_SHOWN = 3;

/**
 * Orchestrator::PlansStep
 *
 * The day's plan runs (O9): who ran each, on what, how much it placed and
 * whether it was committed. A committed run opens on the map with its routes
 * and a hand-off to Routes; a draft opens back in Review.
 *
 * @arg runs / isLoading / isOpening / openedRun / openedRunRows / dayLabel / selectedStop
 * @arg onChoose(run) / onReview() / onAdjust() / onNewPlan() / onSelectStop(vehicleId, orderId) / onShiftDay(days)
 */
export default class OrchestratorPlansStepComponent extends Component {
    @service intl;

    @tracked filter = 'all';

    get filters() {
        const runs = this.args.runs ?? [];
        return FILTERS.map((id) => ({
            id,
            label: this.intl.t(`orchestrator.canvas.plans-filter-${id}`),
            count: id === 'all' ? runs.length : runs.filter((run) => run.status === id).length,
            active: this.filter === id,
        }));
    }

    get rows() {
        const opened = this.args.openedRun?.id;
        return (this.args.runs ?? [])
            .filter((run) => this.filter === 'all' || run.status === this.filter)
            .map((run) => {
                const routes = (run.routes ?? []).map((route) => ({
                    ...route,
                    name: route.driver ?? route.vehicle ?? route.vehicle_id,
                    initials: initials(route.driver ?? route.vehicle) || '?',
                    figures: [this.intl.t('orchestrator.canvas.n-orders', { count: route.orders }), km(route.distance), hm(route.duration)].filter(Boolean).join(' · '),
                }));
                return {
                    run,
                    id: run.id,
                    time: clock(run.created_at),
                    committedTime: clock(run.committed_at),
                    isCommitted: run.status === 'committed',
                    isOpen: opened === run.id,
                    engine: run.engine ? String(run.engine).charAt(0).toUpperCase() + String(run.engine).slice(1) : '',
                    mode: run.mode ? this.intl.t(`orchestrator.mode-${String(run.mode).replace(/_/g, '-')}`) : '',
                    allPlaced: run.orders > 0 && !run.unassigned,
                    distance: km(run.distance),
                    duration: hm(run.duration),
                    routes: routes.slice(0, ROUTES_SHOWN),
                    moreRoutes: Math.max(routes.length - ROUTES_SHOWN, 0),
                    routeCount: routes.length,
                };
            });
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    @action choose(row) {
        this.args.onChoose?.(row.run);
    }

    @action pickStop(row, event) {
        event?.stopPropagation();
        const first = row.stops?.[0];
        if (first) this.args.onSelectStop?.(row.vehicleId, first.orderId);
    }

    @action adjust(event) {
        event?.stopPropagation();
        this.args.onAdjust?.();
    }

    @action review(event) {
        event?.stopPropagation();
        this.args.onReview?.();
    }
}
