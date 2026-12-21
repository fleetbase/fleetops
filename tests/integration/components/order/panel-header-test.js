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

    test('on the canvas: the QR code, the number and status, then what it is and when it went out', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.order = {
            tracking: 'FLE8980852752SG',
            type: 'transport',
            status: 'driver_enroute',
            customer: { id: 'c1', name: 'Meridian Foods' },
            dispatched_at: new Date(2024, 10, 26, 16, 0),
            tracking_number: { qr_code: 'AAAA' },
        };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-sheet-title]').hasText('FLE8980852752SG');
        assert.dom('[data-test-sheet-pill="status"]').hasText('● Driver Enroute').hasClass('is-info');
        assert.dom('[data-test-order-type]').hasText('Transport · Meridian Foods');
        assert.dom('[data-test-order-time]').hasText('Dispatched 26 Nov 2024, 16:00');
        assert.dom('[data-test-order-qr] img').hasAttribute('src', 'data:image/png;base64,AAAA');
    });

    test('canvas status tones, several customers and what is not known', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.order = { tracking: 'FLE1', status: 'completed', payload: { waypoints: [{ customer: { id: 'a' } }, { customer: { id: 'b' } }] } };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-sheet-pill="status"]').hasClass('is-ok');
        assert.dom('[data-test-order-type]').includesText('2 customers');
        assert.dom('[data-test-order-time]').doesNotExist();
        assert.dom('[data-test-order-qr]').doesNotExist();

        this.set('order', { tracking: 'FLE2', status: 'canceled' });
        assert.dom('[data-test-sheet-pill="status"]').hasClass('is-critical');

        this.set('order', { tracking: 'FLE3', status: 'created' });
        assert.dom('[data-test-sheet-pill="status"]').hasClass('is-neutral');

        this.set('order', { tracking: 'FLE4' });
        assert.dom('[data-test-sheet-pill="status"]').doesNotExist();
    });

    test('the classic layout keeps the QR code header', async function (assert) {
        this.owner.register('service:canvas-shell', ClassicShellStub);
        this.order = { tracking: 'FLE8980852752SG', public_id: 'order_abc', status: 'created', tracking_number: { qr_code: 'AAAA' } };
        await render(hbs`<Order::PanelHeader @resource={{this.order}} />`);

        assert.dom('[data-test-sheet-head]').doesNotExist();
        assert.dom('img').hasAttribute('alt', 'order_abc');
        assert.dom(this.element).includesText('FLE8980852752SG');
    });
});
