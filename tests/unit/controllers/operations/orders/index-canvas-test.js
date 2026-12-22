import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { settled } from '@ember/test-helpers';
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
        this.owner.register(
            'service:host-router',
            class extends Service {
                currentRouteName = `${ORDERS_INDEX_ROUTE}.index`;
            }
        );
        this.hostRouter = this.owner.lookup('service:host-router');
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
        // The board's order type chip loads the types once; the chip tests cover that.
        this.controller.boardOrderConfigsRequested = true;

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

    test('table header buttons: classic keeps them all, the canvas drops New and makes the rest icon buttons', function (assert) {
        const classic = this.controller.actionButtons;
        assert.deepEqual(
            classic.map((button) => button.id),
            ['refresh', 'create', 'export', 'import-orders']
        );
        assert.strictEqual(classic[2].text, this.t('common.export'));

        this.shell.isCanvas = true;
        const canvas = this.controller.actionButtons;
        assert.deepEqual(
            canvas.map((button) => button.id),
            ['refresh', 'export', 'import-orders'],
            'New is in the view switch pill instead'
        );
        assert.strictEqual(canvas[0].helpText, this.t('common.refresh'), 'an icon-only button is unchanged');
        assert.strictEqual(canvas[1].text, undefined);
        assert.strictEqual(canvas[1].helpText, this.t('common.export'), 'the label becomes the tooltip');
        assert.strictEqual(canvas[1].wrapperClass, undefined);
    });

    test('board on the canvas: the order type filter is a context bar menu chip', async function (assert) {
        const express = { id: 'cfg_express', name: 'Express' };
        const freight = { id: 'cfg_freight', name: 'Freight' };
        let loads = 0;
        this.controller.store = {
            findAll: (modelName) => {
                loads++;
                assert.strictEqual(modelName, 'order-config');
                return Promise.resolve({ toArray: () => [express, freight] });
            },
        };
        this.shell.isCanvas = true;

        this.controller.changeLayout('kanban');
        await this.controller.loadBoardOrderConfigs();

        const lastChips = () => this.shell.calls.filter(([kind]) => kind === 'context').at(-1)[2];
        let chip = lastChips()[0];
        assert.strictEqual(chip.tone, 'menu');
        assert.strictEqual(chip.label, this.t('common.all-order-types'));
        assert.deepEqual(
            chip.menu.map((item) => [item.label, item.checked]),
            [
                [this.t('common.all-order-types'), true],
                ['Express', false],
                ['Freight', false],
            ]
        );

        chip.menu[2].action();
        assert.strictEqual(this.controller.type, 'cfg_freight', 'choosing a type filters the board');
        assert.strictEqual(this.controller.orderConfig, freight);
        chip = lastChips()[0];
        assert.strictEqual(chip.label, 'Freight', 'the chip names the chosen type');

        chip.menu[0].action();
        assert.strictEqual(this.controller.type, null, 'All order types clears the filter');
        assert.strictEqual(this.controller.orderConfig, null);
        assert.strictEqual(loads, 1, 'the order types load once');

        this.controller.changeLayout('table');
        assert.notOk(
            lastChips().some((c) => c.tone === 'menu'),
            'the table has no type chip'
        );
    });

    test('board type chip: a store result without toArray, or none at all', async function (assert) {
        this.shell.isCanvas = true;
        this.controller.store = { findAll: () => Promise.resolve([{ id: 'a', name: 'A' }]) };
        await this.controller.loadBoardOrderConfigs();
        assert.deepEqual(
            this.controller.boardOrderConfigs.map((c) => c.id),
            ['a']
        );

        this.controller.boardOrderConfigsRequested = false;
        this.controller.store = { findAll: () => Promise.resolve(null) };
        await this.controller.loadBoardOrderConfigs();
        assert.deepEqual(this.controller.boardOrderConfigs, []);
    });

    module('a layout change that arrives through the URL', function (hooks) {
        hooks.beforeEach(function () {
            this.shell.isCanvas = true;
        });

        test('re-syncs the crumbs and backdrop once the render settles', async function (assert) {
            this.controller.layout = 'table';
            assert.strictEqual(this.controller.layout, 'table');
            await settled();

            const context = this.shell.calls.filter(([kind]) => kind === 'context');
            assert.strictEqual(context.length, 1, 'one sync');
            assert.deepEqual(
                context[0][1].map((crumb) => crumb.label),
                ['Fleet-Ops', this.t('menu.orders'), this.t('common.table')]
            );
            assert.true(
                this.shell.calls.some(([kind, owner]) => kind === 'release' && owner === ORDERS_BACKDROP_OWNER),
                'the map layers come off the backdrop'
            );

            this.shell.calls = [];
            this.controller.layout = 'table';
            await settled();
            assert.deepEqual(this.shell.calls, [], 'setting the same layout does nothing');
        });

        test('leaves the crumbs alone while an order sheet is open', async function (assert) {
            this.hostRouter.currentRouteName = `${ORDERS_INDEX_ROUTE}.details.index`;
            this.controller.layout = 'map';
            this.controller.layout = 'kanban';
            await settled();
            assert.deepEqual(this.shell.calls, []);
        });

        test('a sync queued as the controller goes away does nothing', async function (assert) {
            this.controller.layout = 'table';
            this.controller.destroy();
            await settled();
            assert.deepEqual(this.shell.calls, []);
        });
    });
});
