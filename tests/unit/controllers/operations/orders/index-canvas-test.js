import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';
import OrdersIndexController from '@fleetbase/fleetops-engine/controllers/operations/orders/index';
import { ORDERS_BACKDROP_OWNER, ORDERS_INDEX_ROUTE, ORDERS_MAP_LAYERS } from '@fleetbase/fleetops-engine/utils/orders-canvas-context';

class CanvasShellStub extends Service {
    isCanvas = false;
    calls = [];
    requestLayers(...args) {
        this.calls.push(['request', ...args]);
    }
    releaseLayers(...args) {
        this.calls.push(['release', ...args]);
    }
    setContext(...args) {
        this.calls.push(['context', ...args]);
    }
}

class AbilitiesStub extends Service {
    allowed = true;
    can() {
        return this.allowed;
    }
    cannot() {
        return !this.allowed;
    }
}

module('Unit | Controller | operations/orders/index (canvas shell)', function (hooks) {
    setupTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        // The dummy app has no app/ re-export for the orders index controller.
        this.owner.register('controller:operations/orders/index', OrdersIndexController);
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register(
            'service:order-socket-events',
            class extends Service {
                startCompany() {}
            }
        );
        this.shell = this.owner.lookup('service:canvas-shell');
        this.controller = this.owner.lookup('controller:operations/orders/index');
        const intl = this.owner.lookup('service:intl');
        this.t = (key) => intl.t(key);
    });

    test('classic layout: switching views touches neither the backdrop nor the context bar', function (assert) {
        this.controller.changeLayout('table');
        this.controller.changeLayout('map');

        assert.strictEqual(this.controller.layout, 'map');
        assert.deepEqual(this.shell.calls, []);
    });

    test('canvas map view requests the orders layers and sets crumbs and chips', function (assert) {
        this.shell.isCanvas = true;
        this.controller.model = [{ status: 'dispatched', tracker_data: { insights: { is_location_stale: true } } }, { status: 'created' }];

        this.controller.changeLayout('map');

        const [request, context] = this.shell.calls;
        assert.deepEqual(request, ['request', ORDERS_BACKDROP_OWNER, { layers: ORDERS_MAP_LAYERS, mode: 'live', route: ORDERS_INDEX_ROUTE }]);
        assert.strictEqual(context[0], 'context');
        assert.deepEqual(
            context[1].map((crumb) => crumb.label),
            ['Fleet-Ops', 'Orders', this.t('common.map')]
        );
        assert.deepEqual(context[2], [
            { label: '1 active', tone: 'info' },
            { label: '1 stale GPS', tone: 'warn' },
        ]);
    });

    test('canvas table and board views release the layers', function (assert) {
        this.shell.isCanvas = true;

        this.controller.changeLayout('table');
        this.controller.changeLayout('kanban');
        this.controller.releaseCanvas();

        assert.deepEqual(
            this.shell.calls.map(([kind, ...rest]) => (kind === 'context' ? [kind, rest[0].at(-1).label] : [kind, ...rest])),
            [
                ['release', ORDERS_BACKDROP_OWNER],
                ['context', this.t('common.table')],
                ['release', ORDERS_BACKDROP_OWNER],
                ['context', this.t('common.board')],
                ['release', ORDERS_BACKDROP_OWNER],
            ]
        );
        assert.false(this.controller.isSearchVisible, 'table view still hides the map search');
    });

    test('the view switch lists map, table (with the total) and board', function (assert) {
        this.controller.model = { meta: { total: 57 } };

        assert.deepEqual(
            this.controller.canvasViews.map(({ id, label, count }) => [id, label, count]),
            [
                ['map', this.t('common.map'), undefined],
                ['table', this.t('common.table'), 57],
                ['kanban', this.t('common.board'), undefined],
            ]
        );
        this.controller.layout = 'kanban';
        assert.strictEqual(this.controller.canvasViewLabel, this.t('common.board'));
    });

    test('the primary action is New order for users who may create orders', function (assert) {
        const abilities = this.owner.lookup('service:abilities');

        const primary = this.controller.canvasPrimaryAction;
        assert.strictEqual(primary.label, this.t('common.new'));
        assert.strictEqual(primary.icon, 'plus');
        assert.strictEqual(typeof primary.onClick, 'function');

        abilities.allowed = false;
        assert.strictEqual(this.controller.canvasPrimaryAction, null);
    });
});
