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

/** Each detail sheet header on the canvas: [component, resource, title, meta, { pill key: [text, tone] }, tile]. */
const CASES = [
    [
        'driver',
        { name: 'Amara Chen', phone: '+65 8123 4567', email: 'amara@example.test', online: true, vehicle_name: 'CEN-01', status: 'active', photo_url: 'https://example.test/a.png' },
        'Amara Chen',
        '+65 8123 4567 · amara@example.test',
        { online: ['● Online', 'ok'], vehicle: ['Vehicle · CEN-01', 'info'] },
        'img',
    ],
    ['driver', { name: 'Ben Ong', status: 'inactive' }, 'Ben Ong', null, { online: ['Offline', 'neutral'], vehicle: ['No vehicle', 'warn'], status: ['Inactive', 'critical'] }, 'svg'],
    [
        'trailer',
        { displayName: 'TR-9', plate_number: 'ABC-123', code: 'T9', type: 'flat_bed', status: 'out_of_service', isAttached: true },
        'TR-9',
        'ABC-123 · T9 · Flat Bed',
        { status: ['Out Of Service', 'warn'], attached: ['Attached', 'info'] },
        'svg',
    ],
    [
        'vendor',
        { name: 'CityOps', type: 'logistics', email: 'ops@example.test', status: 'active', logo_url: 'https://example.test/l.png' },
        'CityOps',
        'Logistics · ops@example.test',
        {},
        'img',
    ],
    ['contact', { name: 'Kenji Tan', type: 'customer', phone: '+65 9000 0000' }, 'Kenji Tan', 'Customer · +65 9000 0000', {}, 'svg'],
    [
        'issue',
        { title: 'Brake noise', public_id: 'issue_1', type: 'mechanical', category: 'brakes', priority: 'high', status: 'pending' },
        'Brake noise',
        'issue_1 · mechanical / brakes',
        { priority: ['High priority', 'warn'], status: ['Pending', 'warn'] },
        'svg',
    ],
    [
        'device',
        { name: 'Tracker 7', type: 'gps', imei: '356938035643809', connection_status: 'online', attached_to_name: 'CEN-01' },
        'Tracker 7',
        'Gps · 356938035643809',
        { status: ['Online', 'ok'], attached: ['Attached to · CEN-01', 'info'] },
        'svg',
    ],
    [
        'sensor',
        { name: 'Reefer temp', type: 'temperature', serial_number: 'S-1', last_value: 4, unit: '°C', threshold_status: 'warning', status: 'active' },
        'Reefer temp',
        'Temperature · S-1',
        { reading: ['4 °C', 'info'], threshold: ['Warning', 'warn'] },
        'svg',
    ],
    [
        'work-order',
        { subject: 'Replace brake pads', code: 'WO-12', type: 'repair', priority: 'urgent', status: 'in_progress', assignee_name: 'Lee' },
        'Replace brake pads',
        'WO-12 · Repair',
        { priority: ['Urgent priority', 'critical'], status: ['In Progress', 'warn'], assignee: ['Assignee · Lee', 'info'] },
        'svg',
    ],
    [
        'maintenance',
        { type: 'oil_change', priority: 'low', status: 'scheduled', scheduled_at: 'Dec 9, 2026' },
        'Oil Change',
        'Oil Change · Scheduled Dec 9, 2026',
        { priority: ['Low priority', 'neutral'], status: ['Scheduled', 'warn'] },
        'svg',
    ],
    ['part', { name: 'Brake pad', part_number: 'BP-200', type: 'consumable', status: 'low_stock' }, 'Brake pad', 'BP-200 · Consumable', { status: ['Low Stock', 'warn'] }, 'svg'],
    ['equipment', { name: 'Jack', serial_number: 'J-1', type: 'tool', status: 'active' }, 'Jack', 'J-1 · Tool', {}, 'svg'],
];

module('Integration | Component | sheet panel headers (canvas)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.lookup('service:intl').setLocale(['en-us']);
        this.owner.register('service:canvas-shell', CanvasShellStub);
        this.owner.register('component:layout/resource/panel/header-actions', setComponentTemplate(hbs`<div data-test-header-actions>{{yield}}</div>`, class extends Component {}));
    });

    for (const [name, resource, title, meta, expected, tile] of CASES) {
        test(`${name}: ${title}`, async function (assert) {
            this.name = `${name}/panel-header`;
            this.resource = resource;
            await render(hbs`{{component this.name resource=this.resource}}`);

            assert.dom('[data-test-sheet-head]').exists('the B2 header renders on the canvas');
            assert.dom(`[data-test-sheet-tile] ${tile}`).exists(tile === 'img' ? 'the photo fills the tile' : 'the kind icon fills the tile');
            assert.dom('[data-test-sheet-title]').hasText(title);
            if (meta) {
                assert.dom('[data-test-sheet-meta]').hasText(meta);
            } else {
                assert.dom('[data-test-sheet-meta]').doesNotExist();
            }

            const keys = [...this.element.querySelectorAll('[data-test-sheet-pill]')].map((pill) => pill.dataset.testSheetPill);
            assert.deepEqual(keys, Object.keys(expected), 'the pills, in order');
            for (const [key, [text, tone]] of Object.entries(expected)) {
                assert.dom(`[data-test-sheet-pill="${key}"]`).hasText(text).hasClass(`is-${tone}`);
            }
            assert.dom('[data-test-sheet-head] [data-test-header-actions]').exists();
        });
    }
});
