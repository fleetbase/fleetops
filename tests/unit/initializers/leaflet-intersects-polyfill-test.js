import Application from '@ember/application';

import config from 'dummy/config/environment';
import { initialize, polyfillBoundsIntersects } from '@fleetbase/fleetops-engine/initializers/leaflet-intersects-polyfill';
import { module, test } from 'qunit';
import Resolver from 'ember-resolver';
import { run } from '@ember/runloop';

module('Unit | Initializer | leaflet-intersects-polyfill', function (hooks) {
    hooks.beforeEach(function () {
        this.TestApplication = class TestApplication extends Application {
            modulePrefix = config.modulePrefix;
            podModulePrefix = config.podModulePrefix;
            Resolver = Resolver;
        };

        this.TestApplication.initializer({
            name: 'initializer under test',
            initialize,
        });

        this.application = this.TestApplication.create({
            autoboot: false,
        });
    });

    hooks.afterEach(function () {
        run(this.application, 'destroy');
    });

    test('booting patches Bounds.intersects on the Leaflet global at once', async function (assert) {
        const original = window.L;
        const fakeLeaflet = { Bounds: function Bounds() {} };
        window.L = fakeLeaflet;
        try {
            await this.application.boot();
            // whenLeafletReady() resolves at once: one promise hop, no polling interval.
            await Promise.resolve();
            await Promise.resolve();
            assert.strictEqual(typeof fakeLeaflet.Bounds.prototype.intersects, 'function');
        } finally {
            window.L = original;
            window.leaflet = original;
        }
    });

    test('the patched intersects counts touching bounds as intersecting', function (assert) {
        function Bounds(min, max) {
            this.min = min;
            this.max = max;
        }
        polyfillBoundsIntersects({ Bounds });
        const box = (x1, y1, x2, y2) => new Bounds({ x: x1, y: y1 }, { x: x2, y: y2 });

        assert.true(box(0, 0, 10, 10).intersects(box(5, 5, 15, 15)), 'overlapping');
        assert.true(box(0, 0, 10, 10).intersects(box(10, 10, 20, 20)), 'touching at a corner');
        assert.true(box(0, 0, 10, 10).intersects(box(2, 2, 3, 3)), 'contained');
        assert.false(box(0, 0, 10, 10).intersects(box(11, 0, 20, 10)), 'apart on x');
        assert.false(box(0, 0, 10, 10).intersects(box(0, 11, 10, 20)), 'apart on y');
    });
});
