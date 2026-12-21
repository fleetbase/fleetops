import { draftAttributes, draftNeeds, kindsFor } from '@fleetbase/fleetops-engine/utils/create-draft';
import { module, test } from 'qunit';

module('Unit | Utility | create-draft', function () {
    test('only the kinds a user may make are offered', function (assert) {
        const keys = (what, allowed) => kindsFor(what, (permission) => allowed.includes(permission)).map(({ key }) => key);
        assert.deepEqual(keys('customer', ['fleet-ops create vendor', 'fleet-ops create contact']), ['company', 'person']);
        assert.deepEqual(keys('customer', ['fleet-ops create contact']), ['person']);
        assert.deepEqual(keys('facilitator', []), [], 'a carrier alone is nothing to make');
        assert.deepEqual(keys('facilitator', ['fleet-ops create vendor']), ['company', 'carrier']);
    });

    test('what was typed fills in the name, or the address when it has a number', function (assert) {
        assert.deepEqual(draftAttributes('customer', 'company', ' Harbour Grill '), { status: 'active', name: 'Harbour Grill' });
        assert.deepEqual(draftAttributes('customer', 'person', 'Aiko'), { type: 'customer', name: 'Aiko' });
        assert.deepEqual(draftAttributes('facilitator', 'person', ''), { type: 'contact', name: null });
        assert.deepEqual(draftAttributes('place', 'place', '58 Telok Blangah Rd'), { street1: '58 Telok Blangah Rd' });
        assert.deepEqual(draftAttributes('place', 'place', 'North depot'), { name: 'North depot' });
    });

    test('it says what is still missing', function (assert) {
        assert.strictEqual(draftNeeds('company', { name: ' ' }), 'Needs a name');
        assert.strictEqual(draftNeeds('person', { name: 'Aiko' }), null);
        assert.strictEqual(draftNeeds('place', {}), 'Needs an address');
        assert.strictEqual(draftNeeds('place', { street1: '1 Road' }), 'Not on the map yet');
        assert.strictEqual(draftNeeds('place', { street1: '1 Road', hasValidCoordinates: true }), null);
    });
});
