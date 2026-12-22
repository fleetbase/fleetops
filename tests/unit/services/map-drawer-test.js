import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { CLOSE_BELOW, CLOSE_MS, DEFAULT_HEIGHT } from '@fleetbase/fleetops-engine/services/map-drawer';

/** A drawer panel whose height the test sets, as a drag leaves it. */
function panel(height) {
    const element = document.createElement('div');
    element.style.height = `${height}px`;
    document.body.appendChild(element);
    return element;
}

class AppCacheStub extends Service {
    values = {};
    get(key, fallback) {
        return key in this.values ? this.values[key] : fallback;
    }
    set(key, value) {
        this.values[key] = value;
    }
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

module('Unit | Service | map-drawer', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:app-cache', AppCacheStub);
        this.service = this.owner.lookup('service:map-drawer');
        this.minimized = 0;
        this.service.drawer = {
            minimize: (options) => {
                this.minimized++;
                options?.onMinimize?.({});
            },
        };
        this.service.drawerComponent = {};
    });

    test('a drag that leaves it tall enough keeps that height', function (assert) {
        const node = panel(260);
        this.service.handleResizeStart({ drawerPanelNode: node });
        this.service.handleResizeEnd({ drawerPanelNode: node });

        assert.strictEqual(this.service.drawerHeight, 260);
        assert.false(this.service.isMinimized);
        assert.strictEqual(this.minimized, 0);
        node.remove();
    });

    test('a drag below the minimum folds it away and keeps the height it had', async function (assert) {
        const node = panel(300);
        this.service.handleResizeStart({ drawerPanelNode: node });
        node.style.height = `${CLOSE_BELOW - 40}px`;
        this.service.handleResizeEnd({ drawerPanelNode: node });

        assert.strictEqual(node.style.height, '0px', 'it folds down');
        await wait(CLOSE_MS + 40);

        assert.strictEqual(this.minimized, 1, 'then closes');
        assert.true(this.service.isMinimized);
        assert.strictEqual(node.style.height, '300px', 'opened again, it has its height back');
        assert.strictEqual(this.service.drawerHeight, 300);
        node.remove();
    });

    test('with no height worth keeping it opens again at the default', async function (assert) {
        const node = panel(40);
        this.service.drawerHeight = 20;
        this.service.handleResizeStart({ drawerPanelNode: node });
        this.service.handleResizeEnd({ drawerPanelNode: node });
        await wait(CLOSE_MS + 40);

        assert.strictEqual(node.style.height, `${DEFAULT_HEIGHT}px`);
        node.remove();
    });

    test('its own handle is heard: whoever draws for the drawer stops with it', function (assert) {
        const heard = [];
        this.service.on('toggled', (context) => heard.push(context.isMinimized));
        this.service.handleToggle({ isMinimized: true });
        assert.true(this.service.isMinimized);
        this.service.handleToggle({ isMinimized: false });
        assert.false(this.service.isMinimized);
        assert.deepEqual(heard, [true, false]);
    });

    test('tabs report their counts for the header', function (assert) {
        this.service.setCount('Routes', 3);
        this.service.setCount('Routes', 3);
        assert.deepEqual(this.service.counts, { Routes: 3 });
    });
});
