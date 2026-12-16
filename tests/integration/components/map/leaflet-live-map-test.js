import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

module('Integration | Component | map/leaflet-live-map', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        // The engine host provides this; the dummy app does not.
        this.owner.register('service:hostRouter', class extends Service {});
    });

    test('it renders the live map wrapper', async function (assert) {
        await render(hbs`<Map::LeafletLiveMap @wrapperClass="test-live-map" />`);

        assert.dom('.live-map-component.test-live-map').exists();
        assert.dom('[data-test-live-map-offline]').doesNotExist('no drivers loaded, no offline chip');
    });
});
