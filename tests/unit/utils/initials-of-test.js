import { module, test } from 'qunit';
import initialsOf from '@fleetbase/fleetops-engine/utils/initials-of';

module('Unit | Utility | initials-of', function () {
    test('the first letters of the first two words', function (assert) {
        assert.strictEqual(initialsOf('Ava Driver'), 'AD');
        assert.strictEqual(initialsOf('  ken  lee  park '), 'KL');
        assert.strictEqual(initialsOf('Ron'), 'R');
        assert.strictEqual(initialsOf(null), '');
    });
});
