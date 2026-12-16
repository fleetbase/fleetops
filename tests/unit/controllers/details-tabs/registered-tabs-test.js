import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

/**
 * Each routed details view lists the tabs registered into its
 * `fleet-ops:<resource>:details:tabs` registry (stored as
 * `fleet-ops:component:<resource>:details`) after its own tabs.
 */
const DETAILS_VIEWS = [
    ['management/vendors/index/details', 'vendor', 'management.vendors.index.details.virtual'],
    ['management/issues/index/details', 'issue', 'management.issues.index.details.virtual'],
    ['management/fuel-reports/index/details', 'fuel-report', 'management.fuel-reports.index.details.virtual'],
    ['operations/service-rates/index/details', 'service-rate', 'operations.service-rates.index.details.virtual'],
    ['maintenance/inspection-forms/index/details', 'inspection-form', 'maintenance.inspection-forms.index.details.virtual'],
    ['maintenance/inspection-submissions/index/details', 'inspection-submission', 'maintenance.inspection-submissions.index.details.virtual'],
    ['analytics/reports/index/details', 'report', 'analytics.reports.index.details.virtual'],
];

class MenuServiceStub extends Service {
    registries = {};

    getMenuItems(registry) {
        return this.registries[registry];
    }
}

class IntlServiceStub extends Service {
    t(key) {
        return key;
    }
}

module('Unit | Controller | details views | registered tabs', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:universe/menu-service', MenuServiceStub);
        this.owner.register('service:intl', IntlServiceStub);
    });

    for (const [controllerName, resource, virtualRoute] of DETAILS_VIEWS) {
        test(`${controllerName} lists the tabs registered for ${resource}`, function (assert) {
            const menuService = this.owner.lookup('service:universe/menu-service');
            const registered = { _isMenuItem: true, slug: 'acme-tab', label: 'Acme', route: virtualRoute };
            menuService.registries[`fleet-ops:component:${resource}:details`] = [registered];

            const controller = this.owner.lookup(`controller:${controllerName}`);
            const tabs = controller.tabs;

            assert.true(tabs.length > 1, 'keeps its own tabs');
            assert.strictEqual(tabs[tabs.length - 1], registered, 'adds the registered tab last');
            assert.true(Boolean(this.owner.lookup(`route:${virtualRoute.replace(/\./g, '/')}`)), 'has a virtual route for the tab');
        });

        test(`${controllerName} lists only its own tabs when none are registered`, function (assert) {
            const controller = this.owner.lookup(`controller:${controllerName}`);

            assert.true(controller.tabs.every((tab) => tab.route?.startsWith(virtualRoute.replace(/virtual$/, ''))));
        });
    }
});
