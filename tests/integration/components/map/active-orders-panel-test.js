import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const order = (public_id, status, extra = {}) => ({ public_id, tracking: `TRK-${public_id}`, status, pickupName: 'Depot', dropoffName: 'Mall', ...extra });

class OverlayStub extends Service {
    loaded = true;
    closed = 0;
    unassignedOrders = [order('a', 'created', { scheduled_at: '2020-01-01T00:00:00Z' }), order('b', 'created')];
    activeOrders = [order('c', 'started', { driver_assigned: { name: 'Ana Lim' } })];
    loadOrders = { isRunning: false, perform() {} };
    close = () => this.closed++;
}

class RouterStub extends Service {
    transitions = [];
    transitionTo(...args) {
        this.transitions.push(args);
    }
}

module('Integration | Component | map/active-orders-panel (Q2)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:order-list-overlay', OverlayStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);
    });

    test('it groups the orders and lists each once', async function (assert) {
        await render(hbs`<Map::ActiveOrdersPanel />`);

        assert.dom('[data-test-active-order]').exists({ count: 3 });
        assert.dom('[data-test-active-orders-group="all"]').hasAttribute('aria-selected', 'true');
        assert.dom('[data-test-active-orders-group="late"]').includesText('1');
        assert.dom('[data-test-active-orders-group="unassigned"]').includesText('2');
        assert.dom('[data-test-active-orders-group="en_route"]').includesText('1');
        assert.dom('[data-test-active-order="TRK-a"]').hasClass('is-late');
        assert.dom('[data-test-active-order="TRK-b"]').hasClass('is-unassigned');
        assert.dom('[data-test-active-order="TRK-c"]').hasClass('is-en_route');
        assert.dom('[data-test-active-order="TRK-c"]').includesText('Ana Lim · Depot → Mall');
    });

    test('a group and the search narrow the rows', async function (assert) {
        await render(hbs`<Map::ActiveOrdersPanel />`);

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
        await render(hbs`<Map::ActiveOrdersPanel />`);

        await click('[data-test-active-order="TRK-c"]');
        assert.deepEqual(this.owner.lookup('service:host-router').transitions, [['console.fleet-ops.operations.orders.index.details', 'c']]);

        await click('[data-test-active-orders-close]');
        assert.strictEqual(this.owner.lookup('service:order-list-overlay').closed, 1);
    });
});
