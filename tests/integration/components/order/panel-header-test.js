import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import Component from '@glimmer/component';
import { setComponentTemplate } from '@ember/component';

class CanvasShellStub extends Service {
    isCanvas = true;
}

class ClassicShellStub extends Service {
    isCanvas = false;
}

module('Integration | Component | order/panel-header', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        // ember-ui's header actions and badge are out of scope here.
        this.owner.register('component:layout/resource/panel/header-actions', setComponentTemplate(hbs`<div data-test-header-actions></div>`, class extends Component {}));
        this.owner.register('component:badge', setComponentTemplate(hbs`<span class="badge">{{@status}}</span>`, class extends Component {}));
    });

    test('on the canvas: tracking number, meta line, status and driver pills', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.order = {
            tracking: 'FLE8980852752SG',
            type: 'transport',
            createdAt: 'Nov 26, 2026 15:54',
            status: 'driver_enroute',
            driver_assigned: { name: 'Amara Chen' },
            dispatched_at: '2026-11-26 16:00',
            dispatchedAt: 'Nov 26, 16:00',
        };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-order-sheet-title]').hasText('FLE8980852752SG');
        assert.dom('[data-test-order-sheet-meta]').hasText('Transport · Nov 26, 2026 15:54');
        assert.dom('[data-test-order-sheet-pill="status"]').hasText('● Driver Enroute').hasClass('is-info');
        assert.dom('[data-test-order-sheet-pill="driver"]').hasText('Driver · Amara Chen').hasClass('is-info');
        assert.dom('[data-test-order-sheet-pill="dispatched"]').hasText('Dispatched Nov 26, 16:00');
        assert.dom('img').doesNotExist('no QR code on the canvas');
        assert.dom('[data-test-order-sheet-head] [data-test-header-actions]').exists('the actions sit in the header row');
    });

    test('canvas status tones, driver name fallback and no driver', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.order = { tracking: 'FLE1', status: 'completed', driver_name: 'Ben Ong' };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-order-sheet-pill="status"]').hasClass('is-ok');
        assert.dom('[data-test-order-sheet-pill="driver"]').hasText('Driver · Ben Ong');
        assert.dom('[data-test-order-sheet-meta]').doesNotExist('no meta line without a type or date');

        this.set('order', { tracking: 'FLE2', status: 'canceled' });
        assert.dom('[data-test-order-sheet-pill="status"]').hasClass('is-critical');
        assert.dom('[data-test-order-sheet-pill="driver"]').hasText('No driver').hasClass('is-warn');

        this.set('order', { tracking: 'FLE3', status: 'created' });
        assert.dom('[data-test-order-sheet-pill="status"]').hasClass('is-neutral');

        this.set('order', { tracking: 'FLE4' });
        assert.dom('[data-test-order-sheet-pill="status"]').doesNotExist();
    });

    test('the classic layout keeps the QR code header', async function (assert) {
        this.owner.register('service:canvas-shell', ClassicShellStub);
        this.order = { tracking: 'FLE8980852752SG', public_id: 'order_abc', status: 'created', tracking_number: { qr_code: 'AAAA' } };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-order-sheet-head]').doesNotExist();
        assert.dom('img').hasAttribute('alt', 'order_abc');
        assert.dom(this.element).includesText('FLE8980852752SG');
    });
});
