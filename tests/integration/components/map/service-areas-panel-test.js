import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll } from '@ember/test-helpers';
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
    closePanel = () => this.record('closePanel');
    toggleServiceAreaVisibility = (model) => {
        this.record('toggleServiceAreaVisibility', model);
        this.hiddenIds = this.isHidden(model) ? [] : [model.id];
    };
    toggleZoneVisibility = (model) => this.record('toggleZoneVisibility', model);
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
        assert.dom('[data-test-service-areas-row="area"]').includesText('2 zones · hidden');
        assert.dom('[data-test-service-areas-toggle]').hasAttribute('aria-pressed', 'false');
    });

    test('+ Area draws a service area, + on an area draws a zone in it, × closes', async function (assert) {
        await render(hbs`<Map::ServiceAreasPanel />`);

        await click('[data-test-service-areas-add]');
        await click('[data-test-service-areas-add-zone]');
        await click('[data-test-service-areas-close]');

        assert.deepEqual(this.geofence.calls, [
            ['createServiceArea', null],
            ['createZone', 'sa1'],
            ['closePanel', null],
        ]);
    });

    test('without permission there is no + Area; without areas it says so', async function (assert) {
        this.owner.lookup('service:abilities').allowed = false;
        this.owner.lookup('service:service-area-actions').serviceAreas = [];
        await render(hbs`<Map::ServiceAreasPanel />`);

        assert.dom('[data-test-service-areas-add]').doesNotExist();
        assert.dom('[data-test-service-areas-empty]').exists();
    });
});
