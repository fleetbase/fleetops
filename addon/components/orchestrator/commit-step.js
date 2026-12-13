import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * Orchestrator::CommitStep
 *
 * Step 5 (O3's commit panel): the accepted routes, when drivers get them
 * (now, at a time on the plan's day, or kept as drafts), and Commit.
 * Only accepted routes are committed; a rejected route's orders go back to the pool.
 *
 * @arg rows / totals / acceptedCount / routeCount / acceptedOrderCount / rejectedOrderCount / unplacedCount
 * @arg changeSummary   - "3 routes change, 2 new" against the day's routes, or null
 * @arg publishMode     - now | at | draft
 * @arg publishTime / dayLabel / isCommitting
 * @arg onSetPublishMode(mode) / onSetPublishTime(event) / onToggleRejected(vehicleId, rejected)
 * @arg onBack() / onCommit() / onDiscard()
 */
export default class OrchestratorCommitStepComponent extends Component {
    get routes() {
        return (this.args.rows ?? []).filter((row) => !row.unused);
    }

    get publishOptions() {
        const mode = this.args.publishMode ?? 'now';
        return ['now', 'at', 'draft'].map((id) => ({ id, checked: mode === id }));
    }

    @action setRejected(row, rejected) {
        this.args.onToggleRejected?.(row.vehicleId, rejected);
    }
}
