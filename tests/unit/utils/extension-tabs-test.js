import extensionTabs from 'dummy/utils/extension-tabs';
import { module, test } from 'qunit';

const services = (tabs, allowed = true) => ({
    menuService: { getMenuItems: () => tabs },
    abilities: { can: () => allowed },
    contactSummary: { read: (resource, name) => `${resource.id}:${name}` },
});

module('Unit | Utility | extension-tabs', function () {
    test('nothing registered leaves no tabs', function (assert) {
        assert.deepEqual(extensionTabs(services(undefined), 'a:registry', { id: '1' }), []);
        assert.deepEqual(extensionTabs(services([]), 'a:registry', { id: '1' }), []);
    });

    test('a tab needs its permission, one without any is always there', function (assert) {
        const tabs = [{ slug: 'open' }, { slug: 'guarded', permission: 'x list y' }];

        assert.deepEqual(
            extensionTabs(services(tabs, false), 'a:registry', { id: '1' }).map((tab) => tab.slug),
            ['open']
        );
        assert.strictEqual(extensionTabs(services(tabs), 'a:registry', { id: '1' }).length, 2);
    });

    test('a badge function is read for the resource, any other badge is kept', function (assert) {
        const tabs = [
            { slug: 'counted', badge: async () => 3 },
            { slug: 'plain', badge: 2 },
        ];

        assert.deepEqual(
            extensionTabs(services(tabs), 'a:registry', { id: '1' }).map((tab) => tab.badge),
            ['1:tab:counted', 2]
        );
    });
});
