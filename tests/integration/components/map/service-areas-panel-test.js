import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll, triggerKeyEvent, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

class AbilitiesStub extends Service {
    allowed = true;
    can() {
        return this.allowed;
    }
    cannot() {
        return !this.allowed;
    }
}

class GeofenceStub extends Service {
    @tracked hiddenIds = [];
    @tracked drawing = null;
    calls = [];
    isHidden(model) {
        return this.hiddenIds.includes(model.id);
    }
    record(name, model) {
        this.calls.push([name, model?.id ?? null]);
    }
    focusServiceArea = (model) => this.record('focusServiceArea', model);
    focusZone = (model) => this.record('focusZone', model);
    createServiceArea = () => this.record('createServiceArea');
    createZone = (model) => this.record('createZone', model);
    toggleServiceAreaVisibility = (model) => {
        this.record('toggleServiceAreaVisibility', model);
        this.hiddenIds = this.isHidden(model) ? [] : [model.id];
    };
    toggleZoneVisibility = (model) => this.record('toggleZoneVisibility', model);
    editServiceAreaDetails = (model) => this.record('editServiceAreaDetails', model);
    editZoneDetails = (model) => this.record('editZoneDetails', model);
    editServiceArea = (model) => this.record('editServiceArea', model);
    editZone = (model) => this.record('editZone', model);
    deleteServiceArea = (model) => this.record('deleteServiceArea', model);
    deleteZone = (model) => this.record('deleteZone', model);
}

const zone = (id, name, status = 'active') => ({ id, name, status, color: '#2DD4BF' });

module('Integration | Component | map/service-areas-panel (E1)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:geofence', GeofenceStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);
        this.owner.register(
            'service:service-area-actions',
            class extends Service {
                serviceAreas = [
                    { id: 'sa1', name: 'Central', color: '#60A5FA', zones: [zone('z1', 'Orchard'), zone('z2', 'Marina', 'restricted')] },
                    { id: 'sa2', name: 'East', zones: [] },
                ];
            }
        );
        this.geofence = this.owner.lookup('service:geofence');
    });

    test('it lists each service area with its zones beneath it', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        const rows = findAll('[data-test-service-areas-row]');
        assert.deepEqual(
            rows.map((row) => row.getAttribute('data-test-service-areas-row')),
            ['area', 'zone', 'zone', 'area']
        );
        assert.dom(rows[0]).includesText('Central');
        assert.dom(rows[0]).includesText('2 zones');
        assert.dom(rows[2]).includesText('Marina');
        assert.dom(rows[2]).includesText('Restricted');
        assert.dom(rows[3]).includesText('0 zones');
        assert.dom('[data-test-service-areas-add-zone]').exists({ count: 2 }, 'only areas take a new zone');
    });

    test('choosing a row focuses it on the map', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        const rows = findAll('[data-test-service-areas-focus]');
        await click(rows[0]);
        await click(rows[1]);

        assert.deepEqual(this.geofence.calls, [
            ['focusServiceArea', 'sa1'],
            ['focusZone', 'z1'],
        ]);
    });

    test('the eye hides and shows, without focusing the row', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        await click('[data-test-service-areas-toggle]');
        assert.deepEqual(this.geofence.calls, [['toggleServiceAreaVisibility', 'sa1']]);
        assert.dom('[data-test-service-areas-row="area"]').hasClass('is-hidden-layer');
        assert.dom('[data-test-service-areas-row="area"]').includesText('2 zones · Hidden');
        assert.dom('[data-test-service-areas-toggle]').hasAttribute('aria-pressed', 'false');
    });

    test('+ Area draws a service area, + on an area draws a zone in it', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        await click('[data-test-service-areas-add]');
        await click('[data-test-service-areas-add-zone]');

        assert.deepEqual(this.geofence.calls, [
            ['createServiceArea', null],
            ['createZone', 'sa1'],
        ]);
        assert.dom('[data-test-service-areas-close]').doesNotExist('the drawing bar ends the drawing, and the panel with it');
    });

    test('while a zone is drawn its area is marked; while an area is drawn there is no + Area', async function (assert) {
        const [central] = this.owner.lookup('service:service-area-actions').serviceAreas;
        this.geofence.drawing = { mode: 'zone', serviceArea: central };
        await render(hbs`<Map::ServiceAreasPanel />`);

        assert.dom('[data-test-service-areas-row="area"]').hasClass('is-target');
        assert.dom(findAll('[data-test-service-areas-row="area"]')[1]).doesNotHaveClass('is-target');
        assert.dom('[data-test-service-areas-add]').exists('+ Area switches to drawing an area');

        this.geofence.drawing = { mode: 'service-area', serviceArea: null };
        await settled();
        assert.dom('[data-test-service-areas-add]').doesNotExist();
        assert.dom('.is-target').doesNotExist();
    });

    test('without permission there is no + Area; without areas it says so', async function (assert) {
        this.owner.lookup('service:abilities').allowed = false;
        this.owner.lookup('service:service-area-actions').serviceAreas = [];
        await render(hbs`<Map::ServiceAreasPanel />`);

        assert.dom('[data-test-service-areas-add]').doesNotExist();
        assert.dom('[data-test-service-areas-empty]').exists();
    });

    test("an area's ⋯ menu edits its details or boundary, draws a zone in it, or deletes it", async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        const menus = findAll('[data-test-service-areas-menu]');
        assert.strictEqual(menus.length, 4, 'every row, area or zone, has a menu');

        await click(menus[0]);
        assert.dom('[data-test-service-areas-menu]').hasAttribute('aria-expanded', 'true');
        assert.deepEqual(
            findAll('[data-test-service-areas-action]').map((item) => item.getAttribute('data-test-service-areas-action')),
            ['edit', 'boundary', 'zone', 'delete']
        );
        assert.dom('[data-test-service-areas-action="delete"]').hasClass('is-danger');
        assert.dom('[data-test-service-areas-actions] .fb-chrome-menu-separator').exists({ count: 1 }, 'delete sits apart');
        await click(menus[0]);
        assert.dom('[data-test-service-areas-actions]').doesNotExist('its button closes it again');

        for (const id of ['edit', 'boundary', 'zone', 'delete']) {
            await click(findAll('[data-test-service-areas-menu]')[0]);
            await click(`[data-test-service-areas-action="${id}"]`);
            assert.dom('[data-test-service-areas-actions]').doesNotExist(`the menu closes after ${id}`);
        }

        assert.deepEqual(this.geofence.calls, [
            ['editServiceAreaDetails', 'sa1'],
            ['editServiceArea', 'sa1'],
            ['createZone', 'sa1'],
            ['deleteServiceArea', 'sa1'],
        ]);
    });

    test("a zone's ⋯ menu edits its details or boundary, or deletes it", async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        for (const id of ['edit', 'boundary', 'delete']) {
            await click(findAll('[data-test-service-areas-menu]')[1]);
            await click(`[data-test-service-areas-action="${id}"]`);
        }

        assert.deepEqual(this.geofence.calls, [
            ['editZoneDetails', 'z1'],
            ['editZone', 'z1'],
            ['deleteZone', 'z1'],
        ]);
    });

    test('the ⋯ menu closes on Escape, on its button again, or outside it', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        await click('[data-test-service-areas-menu]');
        await triggerKeyEvent(document, 'keydown', 'Escape');
        assert.dom('[data-test-service-areas-actions]').doesNotExist('Escape');

        await click('[data-test-service-areas-menu]');
        await click('[data-test-service-areas-menu]');
        assert.dom('[data-test-service-areas-actions]').doesNotExist('its button again');

        await click('[data-test-service-areas-menu]');
        await click('.fleetops-service-areas-panel-header strong');
        assert.dom('[data-test-service-areas-actions]').doesNotExist('outside it');
    });

    test('without permission the ⋯ menu offers nothing it cannot do, and areas take no zone', async function (assert) {
        this.owner.unregister('service:abilities');
        this.owner.register(
            'service:abilities',
            class extends Service {
                can(permission) {
                    return permission.startsWith('fleet-ops update');
                }
            }
        );
        await render(hbs`<Map::ServiceAreasPanel />`);

        assert.dom('[data-test-service-areas-add-zone]').doesNotExist();
        await click('[data-test-service-areas-menu]');
        assert.deepEqual(
            findAll('[data-test-service-areas-action]').map((item) => item.getAttribute('data-test-service-areas-action')),
            ['edit', 'boundary']
        );
        assert.dom('[data-test-service-areas-actions] .fb-chrome-menu-separator').doesNotExist();
    });
});
