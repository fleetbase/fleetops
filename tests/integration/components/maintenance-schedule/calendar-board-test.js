import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll, waitUntil } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const daysAgo = (n) => new Date(Date.now() - n * 24 * 60 * 60 * 1000);

module('Integration | Component | maintenance-schedule/calendar-board (H3)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.calls = [];
        this.schedules = [
            { id: 's1', title: 'Brake pads', subject_name: 'CEN-04', next_due_date: daysAgo(3) },
            { id: 's2', name: 'Oil change', next_due_date: daysAgo(-2), next_due_odometer: 20000 },
        ];
        this.events = (info, success) => success([]);
        this.onSelect = (schedule) => this.calls.push(['select', schedule.id]);
        this.onCreate = () => this.calls.push(['create']);
        this.onList = () => this.calls.push(['list']);
        this.onInit = (api) => {
            this.api = api;
        };
    });

    hooks.afterEach(function () {
        this.api?.destroy();
    });

    test('the rail lists what needs a slot, and choosing one opens it', async function (assert) {
        await render(hbs`<MaintenanceSchedule::CalendarBoard @schedules={{this.schedules}} @events={{this.events}} @onSelect={{this.onSelect}} @onInit={{this.onInit}} />`);

        assert.dom('[data-test-maintenance-rail-count]').hasText('2');
        const [overdue] = findAll('[data-test-maintenance-rail-card="overdue"]');
        assert.dom(overdue).includesText('CEN-04');
        assert.dom(overdue).includesText('Brake pads');
        assert.dom(overdue).includesText('Overdue 3 days');
        assert.dom('[data-test-maintenance-rail-card="due-soon"]').includesText('Oil change');
        assert.dom('[data-test-maintenance-rail-card="due-soon"]').includesText('Due in 2 days · at 20,000 km');

        await click(overdue);
        assert.deepEqual(this.calls, [['select', 's1']]);
    });

    test('the toolbar drives the calendar: a week to start, then Month, ‹ › and Today', async function (assert) {
        await render(hbs`<MaintenanceSchedule::CalendarBoard @events={{this.events}} @onInit={{this.onInit}} />`);
        await waitUntil(() => document.querySelector('[data-test-maintenance-title]').textContent.trim());

        assert.strictEqual(this.api.view.type, 'dayGridWeek');
        assert.dom('[data-test-maintenance-view="week"]').hasAttribute('aria-checked', 'true');
        assert.dom('[data-test-maintenance-rail-empty]').exists('nothing needs scheduling');

        await click('[data-test-maintenance-view="month"]');
        assert.strictEqual(this.api.view.type, 'dayGridMonth');
        assert.dom('[data-test-maintenance-view="month"]').hasAttribute('aria-checked', 'true');

        const month = this.api.getDate().getMonth();
        await click('[data-test-maintenance-next]');
        assert.strictEqual(this.api.getDate().getMonth(), (month + 1) % 12);
        await click('[data-test-maintenance-prev]');
        await click('[data-test-maintenance-prev]');
        await click('[data-test-maintenance-today]');
        assert.strictEqual(this.api.getDate().getMonth(), new Date().getMonth());
        await waitUntil(() => document.querySelector('[data-test-maintenance-title]').textContent.trim() === this.api.view.title);
        assert.dom('[data-test-maintenance-title]').hasText(this.api.view.title);
    });

    test('+ Schedule and Table view show only with their actions', async function (assert) {
        await render(hbs`<MaintenanceSchedule::CalendarBoard @events={{this.events}} @onInit={{this.onInit}} @onCreate={{this.onCreate}} @onList={{this.onList}} />`);
        await click('[data-test-maintenance-create]');
        await click('[data-test-maintenance-list]');
        assert.deepEqual(this.calls, [['create'], ['list']]);

        this.api.destroy();
        this.api = null;
        await render(hbs`<MaintenanceSchedule::CalendarBoard @events={{this.events}} @onInit={{this.onInit}} />`);
        assert.dom('[data-test-maintenance-create]').doesNotExist();
        assert.dom('[data-test-maintenance-list]').doesNotExist();
    });
});
