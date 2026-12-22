import { module, test } from 'qunit';
import { itemsOf, itemsWithoutStop, parseItemLines, sendItemTo } from '@fleetbase/fleetops-engine/utils/stop-items';

module('Unit | Utility | stop-items', function () {
    test('items follow a saved place by its id and a new address by a shared key', function (assert) {
        const saved = { place: { id: 'p1', isNew: false } };
        const fresh = { place: { id: null, isNew: true } };
        const [crate, box, loose] = [{ name: 'crate' }, { name: 'box' }, { name: 'loose' }];
        sendItemTo(crate, saved);
        sendItemTo(box, fresh);

        assert.strictEqual(crate.destination_uuid, 'p1');
        assert.strictEqual(box.destination_uuid, null);
        assert.ok(box._import_id);
        assert.strictEqual(box._import_id, fresh.place._import_id);
        assert.deepEqual(itemsOf(saved, [crate, box, loose]), [crate]);
        assert.deepEqual(itemsOf(fresh, [crate, box, loose]), [box]);
        assert.deepEqual(itemsWithoutStop([saved, fresh], [crate, box, loose]), [loose]);

        sendItemTo(box, saved);
        assert.deepEqual(itemsOf(saved, [crate, box]), [crate, box]);
        assert.strictEqual(box._import_id, null);
    });

    test('pasted lines are items', function (assert) {
        assert.deepEqual(parseItemLines('Item,Qty,Weight\nChilled crate, 3, 18\n\nDry box\t2\nPallet'), [
            { name: 'Chilled crate', quantity: 3, weight: 18 },
            { name: 'Dry box', quantity: 2, weight: null },
            { name: 'Pallet', quantity: 1, weight: null },
        ]);
    });
});
