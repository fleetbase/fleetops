import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const stop = (id, timing, lat = 1.3, lng = 103.8) => ({
    id,
    name: `Stop ${id}`,
    status: timing === 'on_time' ? 'completed' : 'pending',
    timing,
    location: { latitude: lat, longitude: lng },
});

const manifests = [
    {
        id: 'MAN-1',
        state: 'delayed',
        late_s: 720,
        done: 1,
        total: 3,
        driver: { name: 'Ana Lim' },
        vehicle: { name: 'Van 4' },
        stops: [stop('s1', 'on_time', 1.3, 103.8), stop('s2', 'delayed', 1.4, 103.9), stop('s3', 'upcoming', 1.35, 103.85)],
    },
    { id: 'MAN-2', state: 'scheduled', done: 0, total: 1, driver: { name: 'Ben Tan' }, stops: [stop('s4', 'upcoming')] },
];

class FetchStub extends Service {
    calls = [];
    get(url, params) {
        this.calls.push([url, params]);
        return Promise.resolve({ manifests });
    }
}

class MapManagerStub extends Service {
    calls = [];
    fitBounds(bounds) {
        this.calls.push(['fitBounds', bounds]);
    }
    flyTo(lat, lng, zoom) {
        this.calls.push(['flyTo', lat, lng, zoom]);
    }
}

class RouterStub extends Service {
    transitions = [];
    transitionTo(...args) {
        this.transitions.push(args);
    }
}

module('Integration | Component | map/drawer/route-listing (#377)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:map-manager', MapManagerStub);
        this.owner.register('service:host-router', RouterStub);
        this.owner.lookup('service:intl').setLocale(['en-us']);
    });

    test('it loads the day without geometry and shows the active routes with their stops', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);

        assert.deepEqual(this.owner.lookup('service:fetch').calls[0], ['fleet-ops/manifests/day', { geometry: 0 }]);
        assert.deepEqual(
            findAll('[data-test-route-row]').map((el) => el.dataset.testRouteRow),
            ['MAN-1'],
            'active keeps the delayed route and leaves the scheduled one'
        );
        assert.dom('[data-test-route-filter="active"]').includesText('1');
        assert.dom('[data-test-route-filter="scheduled"]').includesText('1');
        assert.dom('[data-test-route-row="MAN-1"] [data-test-route-stop]').exists({ count: 3 });
        assert.dom('[data-test-route-row="MAN-1"] [data-test-route-stop="delayed"]').hasText('!');
        assert.dom('[data-test-route-row="MAN-1"]').includesText('1 / 3');
    });

    test('a filter and the search narrow the routes', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);

        await click('[data-test-route-filter="scheduled"]');
        assert.deepEqual(
            findAll('[data-test-route-row]').map((el) => el.dataset.testRouteRow),
            ['MAN-2']
        );

        await fillIn('[data-test-route-search]', 'ana');
        assert.dom('[data-test-route-row]').doesNotExist();
    });

    test('a route fits its stops, a stop flies to it and ↗ opens the route', async function (assert) {
        await render(hbs`<Map::Drawer::RouteListing />`);
        const calls = this.owner.lookup('service:map-manager').calls;

        await click('[data-test-route-row="MAN-1"]');
        assert.deepEqual(calls[0], [
            'fitBounds',
            [
                [1.3, 103.8],
                [1.4, 103.9],
            ],
        ]);

        await click('[data-test-route-row="MAN-1"] [data-test-route-stop="delayed"]');
        assert.deepEqual(calls[1], ['flyTo', 1.4, 103.9, 16]);
        assert.strictEqual(calls.length, 2, 'the stop does not also fit the route');

        await click('[data-test-route-row="MAN-1"] [data-test-route-open]');
        assert.deepEqual(this.owner.lookup('service:host-router').transitions, [['console.fleet-ops.operations.routes.index', { queryParams: { manifest: 'MAN-1' } }]]);
    });
});
