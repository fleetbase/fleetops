import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import Component from '@glimmer/component';

class CurrentUserStub extends Service {
    layout = null;
    getOption(key) {
        return key === 'layout' ? this.layout : null;
    }
}

class UniverseStub extends Service {
    registerBackdrop() {}
}

class ShellStub extends Service {
    isCanvas = undefined;
}

class BackdropStub extends Service {
    calls = [];
    active = null;
    request(owner, options) {
        this.calls.push(['request', owner, options]);
        return { owner };
    }
    release(owner) {
        this.calls.push(['release', owner]);
        return true;
    }
}

class ContextBarStub extends Service {
    crumbs = null;
    chips = null;
    setCrumbs(crumbs) {
        this.crumbs = crumbs;
    }
    setChips(chips) {
        this.chips = chips;
    }
}

module('Unit | Service | canvas-shell', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:current-user', CurrentUserStub);
        this.owner.register('service:universe', UniverseStub);
        this.owner.register('service:shell', ShellStub);
        this.owner.register('service:backdrop', BackdropStub);
        this.owner.register('service:context-bar', ContextBarStub);
        window.sessionStorage.removeItem('fleetbase:console-layout');
    });

    hooks.afterEach(function () {
        window.sessionStorage.removeItem('fleetbase:console-layout');
        document.querySelector('#canvas-root-stub')?.remove();
    });

    test('the layout comes from the shell service, else the layout user option', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');
        const shell = this.owner.lookup('service:shell');
        const currentUser = this.owner.lookup('service:current-user');

        assert.false(service.isCanvas, 'classic by default');
        assert.strictEqual(service.layout, 'classic');

        currentUser.layout = 'canvas';
        assert.true(service.isCanvas, 'user option');
        assert.strictEqual(service.layout, 'canvas');

        shell.isCanvas = false;
        assert.false(service.isCanvas, 'the shell service wins when it answers');

        shell.isCanvas = true;
        currentUser.layout = null;
        assert.true(service.isCanvas);
    });

    test('a throwing current user means classic', function (assert) {
        this.owner.register(
            'service:current-user',
            class extends Service {
                getOption() {
                    throw new Error('not loaded');
                }
            }
        );
        assert.false(this.owner.lookup('service:canvas-shell').isCanvas);
    });

    test('it feature-detects the backdrop and context bar', function (assert) {
        this.owner.register('service:backdrop', class extends Service {});
        this.owner.register('service:context-bar', class extends Service {});
        const service = this.owner.lookup('service:canvas-shell');
        const currentUser = this.owner.lookup('service:current-user');
        currentUser.layout = 'canvas';

        assert.strictEqual(service.backdrop, null, 'not a backdrop service');
        assert.strictEqual(service.contextBar, null, 'not a context-bar service');
        assert.false(service.supportsBackdrop);
        assert.false(service.usesBackdrop, 'canvas without backdrop support keeps the classic map');
        assert.false(service.liveMapIsActive);
        assert.strictEqual(service.requestLayers('owner', {}), null);
        assert.false(service.releaseLayers('owner'));
        assert.false(service.setContext([{ label: 'X' }]));
        assert.false(service.setChips([]));
    });

    test('it needs universe.registerBackdrop to use the backdrop', function (assert) {
        this.owner.register('service:universe', class extends Service {});
        const service = this.owner.lookup('service:canvas-shell');
        this.owner.lookup('service:current-user').layout = 'canvas';

        assert.ok(service.backdrop, 'the backdrop service is there');
        assert.false(service.supportsBackdrop, 'but the universe cannot register one');
        assert.false(service.usesBackdrop);
    });

    test('requests and context go through only in the canvas layout', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');
        const backdrop = this.owner.lookup('service:backdrop');
        const contextBar = this.owner.lookup('service:context-bar');
        const currentUser = this.owner.lookup('service:current-user');

        assert.strictEqual(service.requestLayers('orders', { layers: ['drivers'] }), null, 'classic: no request');
        assert.false(service.setContext([{ label: 'Fleet-Ops' }], []), 'classic: no crumbs');
        assert.false(service.setChips([{ label: 'x' }]), 'classic: no chips');
        assert.deepEqual(backdrop.calls, []);
        assert.strictEqual(contextBar.crumbs, null);

        currentUser.layout = 'canvas';
        assert.true(service.supportsBackdrop);
        assert.true(service.usesBackdrop);
        assert.deepEqual(service.requestLayers('orders', { layers: ['drivers'] }), { owner: 'orders' });
        assert.true(service.releaseLayers('orders'));
        assert.deepEqual(backdrop.calls, [
            ['request', 'orders', { layers: ['drivers'] }],
            ['release', 'orders'],
        ]);

        assert.true(service.setContext([{ label: 'Fleet-Ops' }], [{ label: '1 active', tone: 'info' }]));
        assert.deepEqual(contextBar.crumbs, [{ label: 'Fleet-Ops' }]);
        assert.deepEqual(contextBar.chips, [{ label: '1 active', tone: 'info' }]);
        assert.true(service.setContext([{ label: 'Orders' }]));
        assert.deepEqual(contextBar.chips, [], 'chips default to none');
        assert.true(service.setChips([{ label: '2 stale GPS', tone: 'warn' }]));
        assert.deepEqual(contextBar.chips, [{ label: '2 stale GPS', tone: 'warn' }]);
    });

    test('a context bar without setChips still takes crumbs', function (assert) {
        this.owner.register(
            'service:context-bar',
            class extends Service {
                setCrumbs(crumbs) {
                    this.crumbs = crumbs;
                }
            }
        );
        const service = this.owner.lookup('service:canvas-shell');
        this.owner.lookup('service:current-user').layout = 'canvas';

        assert.true(service.setContext([{ label: 'Fleet-Ops' }], [{ label: 'x' }]));
        assert.deepEqual(this.owner.lookup('service:context-bar').crumbs, [{ label: 'Fleet-Ops' }]);
        assert.false(service.setChips([]));
    });

    test('liveMapIsActive asks the backdrop service', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');
        const backdrop = this.owner.lookup('service:backdrop');

        assert.false(service.liveMapIsActive);
        backdrop.active = { name: 'fleet-ops:live-map' };
        assert.true(service.liveMapIsActive, 'from active');
        backdrop.isActive = (name) => name === 'other';
        assert.false(service.liveMapIsActive, 'isActive() wins when present');
    });

    test('hasViewSwitch needs the canvas layout and the component', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');
        this.owner.register('component:layout/view-switch', class extends Component {});

        assert.false(service.hasViewSwitch, 'classic');
        this.owner.lookup('service:current-user').layout = 'canvas';
        assert.true(service.hasViewSwitch);
    });
    test('the session override wins over the user option', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');
        this.owner.lookup('service:current-user').layout = 'classic';

        window.sessionStorage.setItem('fleetbase:console-layout', 'canvas');
        assert.strictEqual(service.chosenLayout, 'canvas');
        assert.true(service.isCanvas);

        window.sessionStorage.setItem('fleetbase:console-layout', 'classic');
        this.owner.lookup('service:current-user').layout = 'canvas';
        assert.false(service.isCanvas);
    });

    test('with no choice made, only the console canvas root means canvas', function (assert) {
        const service = this.owner.lookup('service:canvas-shell');

        assert.strictEqual(service.chosenLayout, null);
        assert.false(service.isCanvas, 'an older console without a canvas root');

        const root = document.createElement('div');
        root.id = 'canvas-root-stub';
        root.setAttribute('data-console-layout', 'canvas');
        document.body.appendChild(root);
        assert.true(service.isCanvas, 'the canvas root is on the page');

        this.owner.lookup('service:current-user').layout = 'something-else';
        assert.true(service.isCanvas, 'an unknown option falls back to the page too');
    });
});
