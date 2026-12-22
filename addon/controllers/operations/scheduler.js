import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/** The scheduler's two views and their routes. */
export const SCHEDULER_VIEWS = {
    orders: 'console.fleet-ops.operations.scheduler.index',
    fleet: 'console.fleet-ops.operations.scheduler.fleet-schedule',
};

export default class OperationsSchedulerController extends Controller {
    @service intl;
    @service canvasShell;
    @service hostRouter;
    @service abilities;
    @service orderActions;

    get tabs() {
        return [
            {
                route: 'operations.scheduler.index',
                label: this.intl.t('scheduler.orders-tab'),
                icon: 'box',
            },
            {
                route: 'operations.scheduler.fleet-schedule',
                label: this.intl.t('scheduler.fleet-schedule-tab'),
                icon: 'calendar-week',
            },
        ];
    }

    /** The canvas: the two tabs are the view switch's views (R1, R2). */
    get canvasViews() {
        return [
            { id: 'orders', label: this.intl.t('scheduler.canvas.orders-view') },
            { id: 'fleet', label: this.intl.t('scheduler.canvas.fleet-view') },
        ];
    }

    get activeView() {
        return String(this.hostRouter.currentRouteName ?? '').startsWith(SCHEDULER_VIEWS.fleet) ? 'fleet' : 'orders';
    }

    /** + New order, on the Orders view, for users who may create one. */
    get canvasPrimaryAction() {
        if (this.activeView !== 'orders' || this.abilities.cannot('fleet-ops create order')) {
            return null;
        }
        return { label: this.intl.t('common.new'), icon: 'plus', onClick: this.orderActions.transition.create };
    }

    @action changeView(id) {
        const route = SCHEDULER_VIEWS[id];
        if (route && id !== this.activeView) {
            return this.hostRouter.transitionTo(route);
        }
    }
}
