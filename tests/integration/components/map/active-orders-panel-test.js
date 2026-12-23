import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll, triggerKeyEvent, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const order = (public_id, status, extra = {}) => ({ public_id, tracking: `TRK-${public_id}`, status, pickupName: 'Depot', dropoffName: 'Mall', ...extra });

class OverlayStub extends Service {
    loaded = true;
    closed = 0;
    reloads = 0;
    unassignedOrders = [order('a', 'created', { scheduled_at: '2020-01-01T00:00:00Z' }), order('b', 'created')];
    activeOrders = [order('c', 'started', { driver_assigned: { id: 'd1', name: 'Ana Lim' } })];
    loadOrders = { isRunning: false, perform: () => this.reloads++ };
    close = () => this.closed++;
}

class RouterStub extends Service {
    transitions = [];
    transitionTo(...args) {
        this.transitions.push(args);
    }
}

class AbilitiesStub extends Service {
    denied = [];
    can(permission) {
        return !this.denied.includes(permission);
    }
}

module('Integration | Component | map/active-orders-panel (Q2)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:order-list-overlay', OverlayStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);

        this.calls = [];
        const record = (name) => (arg) => this.calls.push([name, Array.isArray(arg) ? arg.map((o) => o.public_id) : arg?.public_id]);
        this.rowActions = [
            { id: 'view', label: 'View', icon: 'eye', fn: record('view') },
            { id: 'assign-driver', label: 'Assign driver', icon: 'user-plus', fn: record('assign'), isVisible: (o) => !o.driver_assigned },
            { id: 'dispatch', label: 'Dispatch', icon: 'paper-plane', fn: record('dispatch'), permission: 'fleet-ops dispatch order' },
            { separator: true },
            { id: 'cancel', label: 'Cancel', icon: 'ban', fn: record('cancel') },
        ];
        this.bulkActions = [
            { id: 'bulk-cancel', label: 'Cancel orders', fn: record('bulk-cancel') },
            { id: 'bulk-dispatch', label: 'Dispatch orders', fn: record('bulk-dispatch'), inline: true },
        ];
    });

    test('it groups the orders, each once, with its driver or Unassigned', async function (assert) {
        await render(hbs`<Map::ActiveOrdersPanel @rowActions={{this.rowActions}} @bulkActions={{this.bulkActions}} />`);

        assert.dom('[data-test-active-order]').exists({ count: 3 });
        assert.dom('[data-test-active-orders-group="all"]').hasAttribute('aria-selected', 'true');
        assert.dom('[data-test-active-orders-group="late"]').includesText('1');
        assert.dom('[data-test-active-orders-group="unassigned"]').includesText('2');
        assert.dom('[data-test-active-orders-group="en_route"]').includesText('1');
        assert.dom('[data-test-active-order="TRK-a"]').hasClass('is-late');
        assert.dom('[data-test-active-order="TRK-b"]').hasClass('is-unassigned');
        assert.dom('[data-test-active-order="TRK-c"]').hasClass('is-en_route');
        assert.dom('[data-test-active-order="TRK-c"] [data-test-active-order-driver]').hasText('Ana Lim');
        assert.dom('[data-test-active-order="TRK-b"] [data-test-active-order-driver]').hasText('Unassigned');
        assert.dom('[data-test-active-order="TRK-c"]').includesText('Depot → Mall');
    });

    test('a group and the search narrow the rows; the search finds drivers', async function (assert) {
        await render(hbs`<Map::ActiveOrdersPanel @rowActions={{this.rowActions}} @bulkActions={{this.bulkActions}} />`);

        await click('[data-test-active-orders-group="unassigned"]');
        assert.deepEqual(
            findAll('[data-test-active-order]').map((el) => el.dataset.testActiveOrder),
            ['TRK-a', 'TRK-b']
        );

        await click('[data-test-active-orders-group="all"]');
        await fillIn('[data-test-active-orders-search]', 'ana');
        assert.deepEqual(
            findAll('[data-test-active-order]').map((el) => el.dataset.testActiveOrder),
            ['TRK-c']
        );

        await fillIn('[data-test-active-orders-search]', 'nobody');
        assert.dom('[data-test-active-orders-empty]').exists();
    });

    test('a row opens its order and × closes the panel', async function (assert) {
        await render(hbs`<Map::ActiveOrdersPanel @rowActions={{this.rowActions}} @bulkActions={{this.bulkActions}} />`);

        await click('[data-test-active-order="TRK-c"] [data-test-active-order-open]');
        assert.deepEqual(this.owner.lookup('service:host-router').transitions, [['console.fleet-ops.operations.orders.index.details', 'c']]);

        await click('[data-test-active-orders-close]');
        assert.strictEqual(this.owner.lookup('service:order-list-overlay').closed, 1);
    });

    test('a row offers the quick actions it can take, and all of them under ⋯', async function (assert) {
        this.owner.lookup('service:abilities').denied = ['fleet-ops dispatch order'];
        await render(hbs`<Map::ActiveOrdersPanel @rowActions={{this.rowActions}} @bulkActions={{this.bulkActions}} />`);

        assert.deepEqual(
            findAll('[data-test-active-order="TRK-b"] [data-test-active-order-quick]').map((el) => el.dataset.testActiveOrderQuick),
            ['assign-driver'],
            'no dispatch without the permission'
        );
        assert.dom('[data-test-active-order="TRK-c"] [data-test-active-order-quick]').doesNotExist('a driver is already assigned');

        await click('[data-test-active-order="TRK-b"] [data-test-active-order-quick="assign-driver"]');
        assert.deepEqual(this.calls, [['assign', 'b']]);

        await click('[data-test-active-order="TRK-c"] [data-test-active-order-menu]');
        assert.deepEqual(
            findAll('[data-test-active-order-actions] [data-test-active-order-action]').map((el) => el.dataset.testActiveOrderAction),
            ['view', 'cancel'],
            'only what this order can take'
        );
        assert.dom('[data-test-active-order-actions] [role="separator"]').exists({ count: 1 });

        await click('[data-test-active-order-action="cancel"]');
        assert.deepEqual(this.calls[1], ['cancel', 'c']);
        assert.dom('[data-test-active-order-actions]').doesNotExist('choosing closes the menu');

        await click('[data-test-active-order="TRK-c"] [data-test-active-order-menu]');
        await triggerKeyEvent(document, 'keydown', 'Escape');
        assert.dom('[data-test-active-order-actions]').doesNotExist('Escape closes the menu');
    });

    test('checked orders get the bulk actions, for them alone', async function (assert) {
        // A selection left in the orders table must not ride along.
        this.owner.lookup('service:table-context').table = { selectedRows: [order('stale', 'created')] };
        await render(hbs`<Map::ActiveOrdersPanel @rowActions={{this.rowActions}} @bulkActions={{this.bulkActions}} />`);

        assert.dom('[data-test-selection-bar]').doesNotExist();
        await click('[data-test-active-order="TRK-a"] [data-test-active-order-select]');
        await click('[data-test-active-order="TRK-c"] [data-test-active-order-select]');
        assert.dom('[data-test-active-orders-panel]').hasClass('is-selecting');
        assert.dom('[data-test-selection-bar]').includesText('2 selected');

        await click('[data-test-selection-action]');
        assert.deepEqual(this.calls, [['bulk-dispatch', ['a', 'c']]]);

        const tableContext = this.owner.lookup('service:table-context');
        assert.deepEqual(tableContext.getSelectedRows(), [], 'the table selection does not join in');
        tableContext.untoggleSelectAll();
        await settled();
        assert.dom('[data-test-selection-bar]').doesNotExist('a success clears the selection');
        assert.strictEqual(this.owner.lookup('service:order-list-overlay').reloads, 1, 'and reloads the list');

        await click('[data-test-active-orders-select-all]');
        assert.dom('[data-test-active-order-select]:checked').exists({ count: 3 });
        await click('[data-test-active-orders-select-all]');
        assert.dom('[data-test-active-order-select]:checked').doesNotExist();
    });
});
