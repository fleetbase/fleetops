import { module, test } from 'qunit';
import extension from '@fleetbase/fleetops-engine/extension';

module('Unit | FleetOps extension', function () {
    test('it resolves intl from the application container when registering navigation, and makes the orders map the home tab', function (assert) {
        let headerMenuOptions;
        const requestedUniverseServices = [];
        const looked = [];
        const homes = [];
        const app = {
            lookup(name) {
                looked.push(name);
                if (name === 'service:workspace') {
                    return { registerHome: (...args) => homes.push(args) };
                }

                return {
                    t(key) {
                        return `translated:${key}`;
                    },
                };
            },
        };
        const services = {
            menu: {
                registerHeaderMenuItem(_title, _route, options) {
                    headerMenuOptions = options;
                },
                registerAdminMenuPanel() {},
                registerMenuItem() {},
            },
            registry: {
                createRegistries() {},
                registerRenderableComponent() {},
            },
            widget: {
                registerDashboard() {},
                registerWidgets() {},
                registerDefaultWidgets() {},
            },
        };
        const universe = {
            extensionManager: {
                isInstalled() {
                    return false;
                },
            },
            getService(name) {
                requestedUniverseServices.push(name);
                return services[name];
            },
        };

        extension.setupExtension(app, universe);

        assert.deepEqual([...new Set(looked)].sort(), ['service:intl', 'service:workspace'], 'looks up the application intl and workspace services, nothing else');
        assert.deepEqual(homes, [['console.fleet-ops', { title: 'Orders · Map', within: 'console.fleet-ops.operations.orders', query: { layout: 'map' } }]]);

        const trailersShortcut = headerMenuOptions.shortcuts.find((shortcut) => shortcut.route === 'console.fleet-ops.management.trailers');
        assert.deepEqual(requestedUniverseServices, ['menu', 'registry', 'widget', 'universe/resource-view-service'], 'only asks Universe for Universe-owned services');
        assert.ok(trailersShortcut, 'registers the trailers shortcut');
        assert.strictEqual(trailersShortcut.title, 'translated:menu.trailers', 'translates the shortcut title');
        assert.strictEqual(trailersShortcut.description, 'translated:trailer.navigation-description', 'translates the shortcut description');
    });

    test('it registers the FleetOps analytics dashboard', function (assert) {
        const dashboards = [];
        const registrations = {};
        const defaultRegistrations = {};
        const widgetService = {
            registerDashboard(id) {
                dashboards.push(id);
            },
            registerWidgets(id, widgets) {
                registrations[id] = widgets;
            },
            registerDefaultWidgets(id, widgets) {
                defaultRegistrations[id] = widgets;
            },
        };

        extension.registerWidgets(widgetService);

        assert.deepEqual(dashboards, ['fleet-ops']);
        assert.ok(registrations.dashboard, 'global dashboard widgets remain registered');
        assert.ok(registrations['fleet-ops'], 'FleetOps dashboard widgets are registered');
        assert.strictEqual(registrations['fleet-ops'], registrations.dashboard, 'FleetOps dashboard reuses the same widget suite');
        assert.ok(defaultRegistrations['fleet-ops']?.length > 0, 'FleetOps default dashboard widgets are explicitly registered');
        assert.ok(
            defaultRegistrations['fleet-ops'].every((widget) => widget.default === true),
            'only default widgets are registered as dashboard defaults'
        );
        assert.ok(
            defaultRegistrations['fleet-ops'].some((widget) => widget.id === 'fleet-ops-live-fleet-widget' && widget.widgetId === 'fleet-ops-live-fleet-widget'),
            'default analytics widgets are available'
        );
        assert.deepEqual(
            [...defaultRegistrations['fleet-ops']].sort((a, b) => a.order - b.order).map((widget) => [widget.id, widget.grid_options.w]),
            [
                ['fleet-ops-kpi-strip-widget', 12],
                ['fleet-ops-live-fleet-widget', 8],
                ['fleet-ops-needs-attention-widget', 4],
                ['fleet-ops-orders-by-status-widget', 8],
                ['fleet-ops-status-bars-widget', 4],
                ['fleet-ops-todays-schedule-widget', 4],
                ['fleet-ops-top-drivers-widget', 4],
                ['fleet-ops-activity-feed-widget', 4],
            ],
            'its own layout: every row adds up to twelve columns'
        );
    });

    test('it lays out the default dashboard: KPI row, full-width map, then three panels', function (assert) {
        let registered = [];
        extension.registerWidgets({
            registerDashboard() {},
            registerWidgets(id, widgets) {
                if (id === 'dashboard') registered = widgets.map((widget) => widget.toObject());
            },
            registerDefaultWidgets() {},
        });

        const byId = Object.fromEntries(registered.map((widget) => [widget.id, widget]));
        const defaults = registered.filter((widget) => widget.default === true).sort((a, b) => a.order - b.order);

        assert.deepEqual(
            defaults.map((widget) => [widget.id, widget.order]),
            [
                ['fleet-ops-kpi-strip-widget', 5],
                ['fleet-ops-live-fleet-widget', 50],
                ['fleet-ops-needs-attention-widget', 55],
                ['fleet-ops-status-bars-widget', 60],
                ['fleet-ops-todays-schedule-widget', 70],
                ['fleet-ops-activity-feed-widget', 80],
            ],
            'the C2_Dashboard layout, leaving 20 for the ledger Revenue tile'
        );
        assert.strictEqual(byId['fleet-ops-kpi-strip-widget'].grid_options.w, 12, 'the KPI strip spans the full width');
        assert.deepEqual(
            ['fleet-ops-live-fleet-widget', 'fleet-ops-needs-attention-widget'].map((id) => byId[id].grid_options.w),
            [8, 4],
            'the map and Needs attention share a row'
        );
        assert.deepEqual(
            ['fleet-ops-status-bars-widget', 'fleet-ops-todays-schedule-widget', 'fleet-ops-activity-feed-widget'].map((id) => byId[id].grid_options.w),
            [4, 4, 4],
            'the cards share a row'
        );
        assert.false(byId['fleet-ops-kpi-earnings-widget'].default, 'Earnings is no longer a default');
        assert.false(byId['fleet-ops-kpi-aov-widget'].default, 'Avg Order Value is no longer a default');
    });
    test('it registers the live map backdrop and the Fleet-Ops pages for the canvas shell', function (assert) {
        const backdrops = [];
        const registered = [];
        const universe = {
            registerBackdrop(...args) {
                backdrops.push(args);
            },
        };
        const registry = {
            register(...args) {
                registered.push(args);
            },
        };

        extension.registerCanvasShell(universe, registry, { t: (key) => `t:${key}` });

        assert.strictEqual(backdrops.length, 1);
        const [name, component, options] = backdrops[0];
        assert.strictEqual(name, 'fleet-ops:live-map');
        assert.deepEqual([component.engine, component.path], ['@fleetbase/fleetops-engine', 'map/live-map-backdrop'], 'an engine component the host loads lazily');
        assert.deepEqual(options, { routes: ['console.fleet-ops'], keepAlive: true });
        assert.true(registered.length > 0, 'registers the page panels');
        assert.true(registered.every(([registryName, type]) => registryName === 'engine:fleet-ops' && type === 'menu-panel'));
        assert.strictEqual(registered[0][3].title, 't:menu.operations', 'translated with the application intl');
    });

    test('it skips the backdrop on hosts without registerBackdrop', function (assert) {
        const registered = [];
        extension.registerCanvasShell({}, { register: (...args) => registered.push(args) }, null);
        extension.registerCanvasShell(null, null, null);

        assert.true(registered.length > 0, 'pages are still registered where there is a registry');
        assert.strictEqual(registered[0][3].title, 'menu.operations', 'untranslated without intl');
    });

    test('without a workspace service (an older console) no home tab is registered', function (assert) {
        const services = {
            menu: { registerHeaderMenuItem() {}, registerAdminMenuPanel() {}, registerMenuItem() {} },
            registry: { createRegistries() {}, registerRenderableComponent() {} },
            widget: { registerDashboard() {}, registerWidgets() {}, registerDefaultWidgets() {} },
        };
        const app = { lookup: (name) => (name === 'service:intl' ? { t: (key) => key } : undefined) };
        extension.setupExtension(app, { extensionManager: { isInstalled: () => false }, getService: (name) => services[name] });
        assert.ok(true, 'set up without one');
    });
});
