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
            .map((run) => ({
                run,
                id: run.id,
                time: clock(run.created_at),
                committedTime: clock(run.committed_at),
                isCommitted: run.status === 'committed',
                isOpen: opened === run.id,
                engine: run.engine ?? '',
                mode: run.mode ? this.intl.t(`orchestrator.mode-${String(run.mode).replace(/_/g, '-')}`) : '',
            }));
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
