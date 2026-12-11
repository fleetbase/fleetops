import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import SchedulerController, { SCHEDULER_VIEWS } from '@fleetbase/fleetops-engine/controllers/operations/scheduler';

module('Unit | Controller | operations/scheduler', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.transitions = [];
        this.can = true;
        this.owner.register(
            'service:host-router',
            class extends Service {
                currentRouteName = SCHEDULER_VIEWS.orders;
                transitionTo(route) {
                    context.transitions.push(route);
                }
            }
        );
        this.owner.register(
            'service:abilities',
            class extends Service {
                cannot() {
                    return !context.can;
                }
            }
        );
        this.owner.register(
            'service:order-actions',
            class extends Service {
                transition = { create: () => 'create' };
            }
        );
        this.router = this.owner.lookup('service:host-router');
        this.owner.register('controller:scheduler', SchedulerController);
        this.controller = this.owner.lookup('controller:scheduler');
    });

    test('the two tabs are the view switch: Orders, Fleet schedule', function (assert) {
        assert.deepEqual(
            this.controller.canvasViews.map((view) => view.id),
            ['orders', 'fleet']
        );
        assert.strictEqual(this.controller.tabs.length, 2, 'the classic tabs stay');
        assert.strictEqual(this.controller.activeView, 'orders');

        this.router.currentRouteName = `${SCHEDULER_VIEWS.fleet}`;
        assert.strictEqual(this.controller.activeView, 'fleet');
        this.router.currentRouteName = undefined;
        assert.strictEqual(this.controller.activeView, 'orders');
    });

    test('a view switch goes to its route, not to the one shown', function (assert) {
        this.controller.changeView('fleet');
        this.controller.changeView('orders');
        this.controller.changeView('nope');
        assert.deepEqual(this.transitions, [SCHEDULER_VIEWS.fleet]);
    });

    test('+ New order on Orders, for users who may create one', function (assert) {
        assert.strictEqual(this.controller.canvasPrimaryAction.onClick(), 'create');
        this.can = false;
        assert.strictEqual(this.controller.canvasPrimaryAction, null);
        this.can = true;
        this.router.currentRouteName = SCHEDULER_VIEWS.fleet;
        assert.strictEqual(this.controller.canvasPrimaryAction, null, 'not on the fleet schedule');
    });
});
