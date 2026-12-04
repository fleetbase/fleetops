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

module('Integration | Component | vehicle/panel-header', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        // Settle the locale up front: the intl service otherwise sets it mid-render on first {{t}}.
        this.owner.lookup('service:intl').setLocale(['en-us']);
        // ember-ui's header actions, image and badge are out of scope here.
        this.owner.register('component:layout/resource/panel/header-actions', setComponentTemplate(hbs`<div data-test-header-actions>{{yield}}</div>`, class extends Component {}));
        this.owner.register('component:badge', setComponentTemplate(hbs`<span class="badge">{{yield}}</span>`, class extends Component {}));
        this.owner.register('component:image', setComponentTemplate(hbs`<img data-test-avatar alt="" />`, class extends Component {}));
        this.owner.register('component:attach/tooltip', setComponentTemplate(hbs``, class extends Component {}));
    });

    test('on the canvas: tile, name, meta line, online and driver pills', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.vehicle = {
            displayName: 'CEN-01',
            plate_number: 'GBB-1001',
            year: '2021',
            make: 'Isuzu',
            model: 'NQR 75',
            vendor_name: 'CityOps',
            online: true,
            speed: '38.4',
            status: 'available',
            driver_name: 'Amara Chen',
        };
        await render(hbs`<Vehicle::PanelHeader @resource={{this.vehicle}}>extra action</Vehicle::PanelHeader>`);

        assert.dom('[data-test-vehicle-sheet-tile] svg').exists('a truck icon without a photo');
        assert.dom('[data-test-vehicle-sheet-title]').hasText('CEN-01');
        assert.dom('[data-test-vehicle-sheet-meta]').hasText('GBB-1001 · 2021 Isuzu NQR 75 · CityOps');
        assert.dom('[data-test-vehicle-sheet-pill="online"]').hasText('● Online · 38 km/h').hasClass('is-ok');
        assert.dom('[data-test-vehicle-sheet-pill="driver"]').hasText('Driver · Amara Chen').hasClass('is-info');
        assert.dom('[data-test-vehicle-sheet-pill="status"]').doesNotExist('an available vehicle needs no status pill');
        assert.dom('[data-test-vehicle-sheet-head] [data-test-header-actions]').hasText('extra action', 'the actions and yielded block sit in the header row');
    });

    test('canvas: photo, offline, still, no driver and status tones', async function (assert) {
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.vehicle = { displayName: 'CEN-02', photo_uuid: 'p1', photo_url: 'https://example.test/cen.png', online: true, speed: '0', status: 'maintenance' };
        await render(hbs`<Vehicle::PanelHeader @resource={{this.vehicle}} />`);

        assert.dom('[data-test-vehicle-sheet-tile] img').hasAttribute('src', 'https://example.test/cen.png');
        assert.dom('[data-test-vehicle-sheet-pill="online"]').hasText('● Online');
        assert.dom('[data-test-vehicle-sheet-pill="driver"]').hasText('No driver').hasClass('is-warn');
        assert.dom('[data-test-vehicle-sheet-pill="status"]').hasText('Maintenance').hasClass('is-warn');
        assert.dom('[data-test-vehicle-sheet-meta]').doesNotExist('no meta line without plate, model or vendor');

        this.set('vehicle', { displayName: 'CEN-03', online: false, status: 'inactive' });
        assert.dom('[data-test-vehicle-sheet-pill="online"]').hasText('Offline').hasClass('is-neutral');
        assert.dom('[data-test-vehicle-sheet-pill="status"]').hasText('Inactive').hasClass('is-critical');

        this.set('vehicle', { displayName: 'CEN-04', status: 'reserved', driver: { name: 'Ben Ong' } });
        assert.dom('[data-test-vehicle-sheet-pill="status"]').hasText('Reserved').hasClass('is-info');
        assert.dom('[data-test-vehicle-sheet-pill="driver"]').hasText('Driver · Ben Ong');

        this.set('vehicle', { displayName: 'CEN-05' });
        assert.dom('[data-test-vehicle-sheet-pill="status"]').doesNotExist('no status, no pill');
    });

    test('the classic layout keeps the avatar header', async function (assert) {
        this.owner.register('service:canvas-shell', ClassicShellStub);
        this.vehicle = { displayName: 'CEN-01', online: true, driver_name: 'Amara Chen' };
        await render(hbs`<Vehicle::PanelHeader @resource={{this.vehicle}} />`);

        assert.dom('[data-test-vehicle-sheet-head]').doesNotExist();
        assert.dom('[data-test-avatar]').exists();
        assert.dom('h1').hasText('CEN-01');
        assert.dom(this.element).includesText('Amara Chen');
    });

    test('the classic layout says when no driver is assigned', async function (assert) {
        this.owner.register('service:canvas-shell', ClassicShellStub);
        this.vehicle = { displayName: 'CEN-01' };
        await render(hbs`<Vehicle::PanelHeader @resource={{this.vehicle}} />`);
        assert.dom('h1').hasText('CEN-01');
        assert.dom(this.element).includesText('Offline', 'the online badge says offline');
    });
});
