import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { isShown } from '@fleetbase/fleetops-engine/services/map-layers';

const record = (id, online) => ({ id, online, leafletLayer: { id } });

/** Stands in for the provider-neutral map manager, which shows and hides markers on Leaflet or Google Maps. */
class MapManagerStub extends Service {
    livemap = {
        drivers: [record('d1', true), record('d2', false), { id: 'd3', online: true }],
        vehicles: [record('v1', true)],
        places: [],
    };
    shown = [];
    hidden = [];
    showLayer(layer) {
        layer.__hidden = false;
        this.shown.push(layer.id);
    }
    hideLayer(layer) {
        layer.__hidden = true;
        this.hidden.push(layer.id);
    }
}

module('Unit | Service | map-layers', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:map-manager', MapManagerStub);
    });

    test('a record shows when its layer is visible and it matches the filter', function (assert) {
        assert.true(isShown({ online: false }, { visible: true, filter: 'all' }));
        assert.true(isShown({ online: true }, { visible: true, filter: 'online' }));
        assert.false(isShown({ online: false }, { visible: true, filter: 'online' }));
        assert.true(isShown({}, { visible: true, filter: 'offline' }));
        assert.false(isShown({ online: true }, { visible: false, filter: 'all' }));
        assert.false(isShown({ online: true }, null));
    });

    test('hiding a layer hides each of its markers through the map manager and showing it again shows them', function (assert) {
        const layers = this.owner.lookup('service:map-layers');
        const visibility = this.owner.lookup('service:map-manager');

        assert.true(layers.isDefault);
        layers.toggle('drivers');
        assert.false(layers.state.drivers.visible);
        assert.false(layers.isDefault);
        assert.deepEqual(visibility.hidden, ['d1', 'd2'], 'a driver with no marker yet is skipped');

        layers.toggle('drivers');
        assert.deepEqual(visibility.shown, ['d1', 'd2']);

        layers.apply('drivers');
        assert.deepEqual(visibility.shown, ['d1', 'd2'], 'markers already shown are left alone');
    });

    test('shows answers for a marker added later', function (assert) {
        const layers = this.owner.lookup('service:map-layers');

        assert.true(layers.shows('places', {}));
        layers.toggle('places');
        assert.false(layers.shows('places', {}));
        layers.setFilter('vehicles', 'offline');
        assert.false(layers.shows('vehicles', { online: true }));
        assert.true(layers.shows('vehicles', { online: false }));
        assert.true(layers.shows('service-areas', {}), 'anything not a fleet layer shows');
    });

    test('a filter shows the layer, narrows it and counts what it keeps', function (assert) {
        const layers = this.owner.lookup('service:map-layers');
        const visibility = this.owner.lookup('service:map-manager');

        layers.setVisible('drivers', false);
        visibility.shown = [];
        visibility.hidden = [];
        layers.setFilter('drivers', 'online');

        assert.deepEqual(layers.state.drivers, { visible: true, filter: 'online' });
        assert.deepEqual(visibility.shown, ['d1']);
        assert.deepEqual(visibility.hidden, [], 'd2 was hidden already');
        assert.strictEqual(layers.countOf('drivers'), 2, 'drivers online, with a marker or not');
        assert.strictEqual(layers.countOf('vehicles'), 1);

        layers.setFilter('drivers', 'nobody');
        assert.strictEqual(layers.state.drivers.filter, 'online', 'an unknown filter changes nothing');

        layers.reset();
        assert.true(layers.isDefault);
    });
});
