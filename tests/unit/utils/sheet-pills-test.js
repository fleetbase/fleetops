import { module, test } from 'qunit';
import { metaLine, onlinePill, pills, priorityPill, relationPill, statusPill } from '@fleetbase/fleetops-engine/utils/sheet-pills';

module('Unit | Utility | sheet-pills', function () {
    test('statusPill leaves quiet statuses unsaid and tones the rest', function (assert) {
        assert.strictEqual(statusPill('active'), null);
        assert.strictEqual(statusPill(''), null);
        assert.strictEqual(statusPill(null), null);
        assert.deepEqual(statusPill('in maintenance'), { key: 'status', label: 'In Maintenance', tone: 'warn' }, 'spaces and dashes read as underscores');
        assert.strictEqual(statusPill('Retired').tone, 'critical');
        assert.strictEqual(statusPill('online').tone, 'ok');
        assert.strictEqual(statusPill('reserved').tone, 'info', 'anything else is informational');
        assert.deepEqual(statusPill('active', { quiet: [] }), { key: 'status', label: 'Active', tone: 'info' }, 'quiet can be overridden');
    });

    test('priorityPill', function (assert) {
        assert.strictEqual(priorityPill(undefined), null);
        assert.deepEqual(priorityPill('High'), { key: 'priority', label: 'High priority', tone: 'warn' });
        assert.strictEqual(priorityPill('urgent').tone, 'critical');
        assert.strictEqual(priorityPill('low').tone, 'neutral');
        assert.strictEqual(priorityPill('whenever').tone, 'info');
    });

    test('relationPill and onlinePill', function (assert) {
        assert.deepEqual(relationPill('driver', 'Driver', 'Amara Chen'), { key: 'driver', label: 'Driver · Amara Chen', tone: 'info' });
        assert.deepEqual(relationPill('driver', 'Driver', null), { key: 'driver', label: 'No driver', tone: 'warn' });
        assert.deepEqual(relationPill('vehicle', 'Vehicle', '', { missing: 'Unassigned' }).label, 'Unassigned');
        assert.strictEqual(relationPill('attached', 'Attached to', null, { missing: null }), null);

        assert.deepEqual(onlinePill(false), { key: 'online', label: 'Offline', tone: 'neutral' });
        assert.deepEqual(onlinePill(true), { key: 'online', label: '● Online', tone: 'ok' });
        assert.strictEqual(onlinePill(true, '38 km/h').label, '● Online · 38 km/h');
    });

    test('metaLine and pills drop the empty parts', function (assert) {
        assert.strictEqual(metaLine('GBB-1001', null, ' ', undefined, ['2021 Isuzu', 'CityOps'], 0), 'GBB-1001 · 2021 Isuzu · CityOps · 0');
        assert.strictEqual(metaLine(), '');
        assert.deepEqual(pills(null, { key: 'a' }, [undefined, { key: 'b' }]), [{ key: 'a' }, { key: 'b' }]);
    });
});
