import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * Orchestrator::UnplacedPanel
 *
 * Review's "Couldn't place N" card over the map (O3): each order the engine
 * left out with its reason (`unassigned_reasons`), a re-run on just those,
 * and each one draggable onto a route to place it by hand.
 *
 * @arg items      - [{ id, order, tracking, address, reason, message, window, weight }]
 * @arg isRunning
 * @arg onRerun()
 * @arg onDragStart(order, event)
 */
export default class OrchestratorUnplacedPanelComponent extends Component {
    @tracked collapsed = false;

    @action toggle() {
        this.collapsed = !this.collapsed;
    }

    @action dragStart(item, event) {
        if (item.order) this.args.onDragStart?.(item.order, event);
    }
}
