import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { setupIntl } from 'ember-intl/test-support';
import Service from '@ember/service';

class CanvasShellStub extends Service {
    isCanvas = true;
}

class OrderActionsStub extends Service {
    assignDriver() {}
}

module('Integration | Component | order/kanban-card', function (hooks) {
    setupRenderingTest(hooks);
    setupIntl(hooks, 'en-us');

    hooks.beforeEach(function () {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.owner.register('service:order-actions', OrderActionsStub);
    });

    test('on the canvas it is a compact tile: tracking, route, driver', async function (assert) {
        this.card = {
            tracking: 'FLE9883231951SG',
            payload: { pickup: { name: 'Raffles Quay' }, dropoff: { address: 'ION Orchard, 2 Orchard Turn' } },
            driver_assigned: { name: 'Amara Chen' },
            tracker_data: { insights: { is_location_stale: true } },
        };
        await render(hbs`<Order::KanbanCard @card={{this.card}} />`);

        assert.dom('[data-test-kanban-tile] .fleetops-kanban-tile-id').hasText('FLE9883231951SG');
        assert.dom('[data-test-kanban-tile-route]').hasText('Raffles Quay → ION Orchard, 2 Orchard Turn', 'a place shows its name, else its address');
        assert.dom('[data-test-kanban-tile-driver]').hasText('Amara Chen');
        assert.dom('[data-test-kanban-tile-tag]').hasText('Stale GPS');
        assert.dom('[data-test-kanban-tile-assign]').doesNotExist('an assigned order has no assign button');
    });

    test('a multi-drop order without a driver', async function (assert) {
        this.card = {
            tracking: 'FLE1',
            payload: { isMultiDrop: true, firstWaypoint: { street1: '1 Jurong East St' }, lastWaypoint: null },
        };
        await render(hbs`<Order::KanbanCard @card={{this.card}} />`);

        assert.dom('[data-test-kanban-tile-route]').hasText('1 Jurong East St → —', 'first and last waypoint, with a dash for a missing one');
        assert.dom('[data-test-kanban-tile-driver]').hasText('No driver').hasClass('is-unassigned');
        assert.dom('[data-test-kanban-tile-assign]').exists();
        assert.dom('[data-test-kanban-tile-tag]').doesNotExist();
    });

    test('in the classic layout it keeps the full card', async function (assert) {
        this.owner.lookup('service:canvas-shell').isCanvas = false;
        this.card = { tracking: 'FLE2', payload: { pickup: { address: 'A' }, dropoff: { address: 'B' } } };
        await render(hbs`<Order::KanbanCard @card={{this.card}} />`);

        assert.dom('[data-test-kanban-tile]').doesNotExist();
        assert.dom('.kanban-card-title').hasText('FLE2');
    });
});
