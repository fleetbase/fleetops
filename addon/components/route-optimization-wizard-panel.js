import Component from '@glimmer/component';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { next } from '@ember/runloop';
import contextComponentCallback from '@fleetbase/ember-core/utils/context-component-callback';
import applyContextComponentArguments from '@fleetbase/ember-core/utils/apply-context-component-arguments';

export default class RouteOptimizationWizardPanelComponent extends Component {
    @service sidebar;
    @service hostRouter;

    /**
     * Constructs the component and applies initial state. `@onLoad` is called once
     * rendered, as the overlay's onLoad was, so the page loads the selected orders.
     */
    constructor(owner, { controller }) {
        super(...arguments);
        this.controller = controller;
        applyContextComponentArguments(this);
        next(this, this.didLoad);
    }

    didLoad() {
        if (this.isDestroying || this.isDestroyed) {
            return;
        }

        this.sidebar.hide();
        contextComponentCallback(this, 'onLoad', this);
    }

    /**
     * Closes the panel: back to the routes, unless `@onPressCancel` handles it.
     *
     * @action
     */
    @action onPressCancel() {
        if (contextComponentCallback(this, 'onPressCancel')) {
            return;
        }

        return this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index');
    }
}
