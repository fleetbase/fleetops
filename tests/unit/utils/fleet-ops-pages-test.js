import { module, test } from 'qunit';
import { CANVAS_PAGES_FLAG, FLEET_OPS_PAGES_REGISTRY, FLEET_OPS_PAGE_SECTIONS, buildFleetOpsPagePanels, registerFleetOpsPages } from '@fleetbase/fleetops-engine/utils/fleet-ops-pages';

module('Unit | Utility | fleet-ops-pages', function () {
    test('it builds one flagged panel per section with full route names', function (assert) {
        const panels = buildFleetOpsPagePanels((key) => `t:${key}`);

        assert.strictEqual(panels.length, FLEET_OPS_PAGE_SECTIONS.length);
        assert.deepEqual(
            panels.map((panel) => panel.slug),
            ['fleet-ops-operations', 'fleet-ops-resources', 'fleet-ops-maintenance', 'fleet-ops-connectivity', 'fleet-ops-analytics', 'fleet-ops-settings']
        );

        const [operations] = panels;
        assert.strictEqual(operations.title, 't:menu.operations');
        assert.true(operations[CANVAS_PAGES_FLAG]);
        assert.true(operations._isMenuPanel);

        const orders = operations.items[0];
        assert.deepEqual(
            { title: orders.title, route: orders.route, permission: orders.permission, icon: orders.icon },
            { title: 't:menu.orders', route: 'console.fleet-ops.operations.orders', permission: 'fleet-ops list order', icon: 'map-location-dot' }
        );
        assert.true(orders._isPanelItem);
        assert.true(orders[CANVAS_PAGES_FLAG]);

        const analyticsDashboard = panels[4].items[0];
        assert.strictEqual(analyticsDashboard.title, 'Dashboard', 'plain labels are not translated');

        const routes = panels.flatMap((panel) => panel.items.map((item) => item.route));
        assert.notOk(routes.includes('console.fleet-ops.management.index'), 'no Radar page');
        assert.notOk(routes.includes('console.fleet-ops.maintenance.index'), 'no Maintenance Hub page');
        assert.notOk(routes.includes('console.fleet-ops.settings.index'), 'no Settings Hub page');
    });

    test('it falls back to the key when there is no translation', function (assert) {
        assert.strictEqual(buildFleetOpsPagePanels()[0].title, 'menu.operations', 'no translate function');
        assert.strictEqual(buildFleetOpsPagePanels(() => 'Missing translation "menu.operations"')[0].title, 'menu.operations', 'missing translation');
        assert.strictEqual(buildFleetOpsPagePanels(() => '')[0].title, 'menu.operations', 'empty translation');
        assert.strictEqual(
            buildFleetOpsPagePanels(() => {
                throw new Error('no locale');
            })[0].title,
            'menu.operations',
            'throwing translate'
        );
    });

    test('it registers the panels in the engine:fleet-ops menu registry', function (assert) {
        const registered = [];
        const registry = {
            register(...args) {
                registered.push(args);
            },
        };

        const panels = registerFleetOpsPages(registry, (key) => key);

        assert.strictEqual(registered.length, panels.length);
        assert.deepEqual(registered[0].slice(0, 3), [FLEET_OPS_PAGES_REGISTRY, 'menu-panel', 'fleet-ops-operations']);
        assert.strictEqual(registered[0][3], panels[0]);
        assert.deepEqual(registerFleetOpsPages(null), [], 'no registry service');
        assert.deepEqual(registerFleetOpsPages({}), [], 'registry service without register');
    });
});
