import { module, test } from 'qunit';
import { copiedMeta, copiedOptions, copySummary } from '@fleetbase/fleetops-engine/utils/copy-order';

module('Unit | Utility | copy-order', function () {
    test('options are copied, less what the order has none of', function (assert) {
        const skills = ['cold'];
        const options = copiedOptions({ adhoc: false, pod_required: true, pod_method: null, required_skills: skills, driver: {}, status: 'completed' });

        assert.deepEqual(options, { adhoc: false, pod_required: true, required_skills: ['cold'] });
        assert.notStrictEqual(options.required_skills, skills, 'its own list');
    });

    test('what the system keeps in metadata stays behind', function (assert) {
        assert.deepEqual(copiedMeta({ po_number: 'PO-1', _import_id: 'x' }), { po_number: 'PO-1' });
        assert.deepEqual(copiedMeta(null), {});
    });

    test('an order in a line', function (assert) {
        const payload = { pickup: { name: 'Hub' }, waypoints: [{ place: { street1: '1 First St' } }], dropoff: { address: '9 Last St' } };

        assert.deepEqual(copySummary({ tracking: 'FLE1', customer: { name: 'Meridian' }, payload }), { number: 'FLE1', customer: 'Meridian', route: 'Hub → 9 Last St', stops: 3 });
        assert.deepEqual(copySummary({ public_id: 'order_1' }), { number: 'order_1', customer: '—', route: '—', stops: 0 });
    });
});
