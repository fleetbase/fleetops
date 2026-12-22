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
        assert.dom('[data-test-kanban-tile]').hasClass('is-alert', 'stale GPS edges it in red');
        assert.dom('[data-test-kanban-tile-time]').hasText('no ETA');
    });

    test('the time is the ETA, or when it was completed; a failed order is flagged', async function (assert) {
        const at = new Date(2026, 11, 7, 18, 42);
        const clock = (date) => date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
        this.card = { tracking: 'FLE3', status: 'dispatched', payload: {}, tracker_data: { eta: { completion_at: at.toISOString() } } };
        await render(hbs`<Order::KanbanCard @card={{this.card}} />`);
        assert.dom('[data-test-kanban-tile-time]').hasText(`ETA ${clock(at)}`);
        assert.dom('[data-test-kanban-tile]').doesNotHaveClass('is-alert');

        this.set('card', { tracking: 'FLE4', status: 'completed', updated_at: at.toISOString(), payload: {} });
        assert.dom('[data-test-kanban-tile-time]').hasText(`${clock(at)} ✓`);

        this.set('card', { tracking: 'FLE5', status: 'completed', updated_at: 'not a date', payload: {} });
        assert.dom('[data-test-kanban-tile-time]').hasText('✓');

        this.set('card', { tracking: 'FLE6', status: 'failed', payload: {}, tracker_data: { insights: { is_location_stale: true } } });
        assert.dom('[data-test-kanban-tile]').hasClass('is-alert');
        assert.dom('[data-test-kanban-tile-tag]').hasText('Failed').hasClass('is-critical', 'failed wins over stale GPS');

        this.set('card', { tracking: 'FLE7', status: 'canceled', payload: {} });
        assert.dom('[data-test-kanban-tile-tag]').hasText('Canceled');
    });

    test('a multi-drop order without a driver', async function (assert) {
        this.card = {
            tracking: 'FLE1',
            payload: { isMultiDrop: true, firstWaypoint: { street1: '1 Jurong East St' }, lastWaypoint: null },
        };
        await render(hbs`<Order::KanbanCard @card={{this.card}} />`);

        assert.dom('[data-test-kanban-tile-route]').hasText('1 Jurong East St → —', 'first and last waypoint, with a dash for a missing one');
        assert.dom('[data-test-kanban-tile-driver]').hasText('Unassigned').hasClass('is-unassigned');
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
