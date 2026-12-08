import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { isShown } from '@fleetbase/fleetops-engine/services/map-layers';

class MapManagerStub extends Service {
    livemap = {
        drivers: [
            { id: 'd1', online: true },
            { id: 'd2', online: false },
        ],
        vehicles: [{ id: 'v1', online: true }],
        places: [],
    };
}

class VisibilityStub extends Service {
    shown = [];
    hidden = [];
    showModelLayer(record) {
        this.shown.push(record.id);
    }
    hideModelLayer(record) {
        this.hidden.push(record.id);
    }
}

module('Unit | Service | map-layers', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:map-manager', MapManagerStub);
        this.owner.register('service:leaflet-layer-visibility-manager', VisibilityStub);
    });

    test('a record shows when its layer is visible and it matches the filter', function (assert) {
        assert.true(isShown({ online: false }, { visible: true, filter: 'all' }));
        assert.true(isShown({ online: true }, { visible: true, filter: 'online' }));
        assert.false(isShown({ online: false }, { visible: true, filter: 'online' }));
        assert.true(isShown({}, { visible: true, filter: 'offline' }));
        assert.false(isShown({ online: true }, { visible: false, filter: 'all' }));
        assert.false(isShown({ online: true }, null));
    });

    test('hiding a layer hides each of its markers and showing it again shows them', function (assert) {
        const layers = this.owner.lookup('service:map-layers');
        const visibility = this.owner.lookup('service:leaflet-layer-visibility-manager');

        assert.true(layers.isDefault);
        layers.toggle('drivers');
        assert.false(layers.state.drivers.visible);
        assert.false(layers.isDefault);
        assert.deepEqual(visibility.hidden, ['d1', 'd2']);

        layers.toggle('drivers');
        assert.deepEqual(visibility.shown, ['d1', 'd2']);
    });

    test('a filter shows the layer, narrows it and counts what it keeps', function (assert) {
        const layers = this.owner.lookup('service:map-layers');
        const visibility = this.owner.lookup('service:leaflet-layer-visibility-manager');

        layers.setVisible('drivers', false);
        visibility.shown = [];
        visibility.hidden = [];
        layers.setFilter('drivers', 'online');

        assert.deepEqual(layers.state.drivers, { visible: true, filter: 'online' });
        assert.deepEqual(visibility.shown, ['d1']);
        assert.deepEqual(visibility.hidden, ['d2']);
        assert.strictEqual(layers.countOf('drivers'), 1);
        assert.strictEqual(layers.countOf('vehicles'), 1);

        layers.setFilter('drivers', 'nobody');
        assert.strictEqual(layers.state.drivers.filter, 'online', 'an unknown filter changes nothing');

        layers.reset();
        assert.true(layers.isDefault);
    });
});
