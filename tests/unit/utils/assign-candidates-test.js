import { module, test } from 'qunit';
import { driveLine, driverRow, filterRows, firstChoice, vehicleRow } from '@fleetbase/fleetops-engine/utils/assign-candidates';

const NOW = new Date(2026, 11, 21, 9, 0);
const at = (hours, minutes = 0) => new Date(2026, 11, 21, hours, minutes).toISOString();
const van = { name: 'Isuzu NPR', plate: 'GBH 4471K', type: 'van', capacity_kg: 1200 };
const daniel = { id: 'd', name: 'Daniel Ong', online: true, vehicle: van, carrying_kg: 0, drive: { seconds: 480, metres: 5600 }, shift_ends_at: at(18), skills: ['Cold_Chain'] };
const needs = { weight_kg: 198, vehicle_types: ['van', 'reefer'], skills: ['cold_chain'], window_start: at(8, 45), window_end: at(9, 45) };
const fact = (row, label) => row.facts.find((entry) => entry.label === label)?.value;

module('Unit | Utility | assign-candidates', function () {
    test('a driver who fits says how far, when, and what they would carry', function (assert) {
        const row = driverRow(daniel, needs, NOW);
        assert.strictEqual(row.line, 'Online · free · GBH 4471K');
        assert.strictEqual(row.short, '8 min');
        assert.strictEqual(fact(row, 'To the first stop'), '5.6 km · 8 min');
        assert.strictEqual(fact(row, 'Reaches it'), '09:08, in window');
        assert.strictEqual(fact(row, 'Load after'), '198 of 1,200 kg');
        assert.strictEqual(fact(row, 'Works until'), '18:00');
        assert.true(row.isFree);
        assert.true(row.canDo);
        assert.true(/as the order asks/.test(row.fits));
    });

    test('what does not fit is said, and it never blocks', function (assert) {
        const row = driverRow({ ...daniel, skills: [], vehicle: { ...van, type: 'car', capacity_kg: 100 }, drive: { seconds: 3600, metres: 40000 }, shift_ends_at: at(8) }, needs, NOW);
        assert.strictEqual(row.problems.length, 5);
        assert.strictEqual(row.short, 'Too late');
        assert.false(row.canDo);
        assert.strictEqual(row.fits, null);
    });

    test('before there is a first stop to measure to, it says nothing rather than No location', function (assert) {
        assert.strictEqual(driverRow({ ...daniel, drive: null, location: { latitude: 1.3, longitude: 103.8 } }, {}, NOW).short, null);
        const silent = driverRow({ ...daniel, drive: null, location: null }, {}, NOW);
        assert.strictEqual(silent.short, 'No location');
        assert.strictEqual(fact(silent, 'To the first stop'), 'No location');
    });

    test('no arrival is promised for a driver with a job at hand or offline', function (assert) {
        const busy = driverRow({ ...daniel, job: { tracking: 'FSG-0397' }, open_orders: 1 }, needs, NOW);
        assert.strictEqual(busy.line, 'Online · on FSG-0397 · GBH 4471K');
        assert.strictEqual(fact(busy, 'Reaches it'), undefined);
        assert.false(busy.isFree);
        const until = driverRow({ ...daniel, job: { tracking: 'FSG-0397', free_at: at(11, 5) } }, needs, NOW);
        assert.strictEqual(until.vehicleLine, 'GBH 4471K, Van · free at about 11:05');
        assert.strictEqual(until.short, 'Too late');
        assert.strictEqual(driverRow({ ...daniel, online: false }, needs, NOW).short, 'Offline');
    });

    test('a straight line is not passed off as the road', function (assert) {
        assert.strictEqual(driveLine({ seconds: 600, metres: 12400, is_estimate: true }), '12 km · about 10 min');
        assert.strictEqual(driveLine(null), null);
    });

    test('a vehicle says who has it and whether the load fits', function (assert) {
        const free = vehicleRow({ id: 'v', ...van, carrying_kg: 0 }, needs);
        assert.strictEqual(free.short, 'Free');
        const heavy = vehicleRow({ id: 'w', ...van, carrying_kg: 1100, driver: { name: 'Wei Ling Tan' } }, needs);
        assert.strictEqual(heavy.short, 'Too heavy');
        assert.true(/98 kg more/.test(heavy.problems[0]));
        assert.true(/does not take it from them/.test(heavy.remark));
    });

    test('the one it has is open first, else the first that is free and fits', function (assert) {
        const rows = [
            { id: 'a', isFree: false, canDo: true },
            { id: 'b', isFree: true, canDo: true },
        ];
        assert.strictEqual(firstChoice(rows), 'b');
        assert.strictEqual(firstChoice(rows, 'a'), 'a');
        assert.strictEqual(firstChoice([]), null);
        assert.deepEqual(
            filterRows(rows, 'free').map(({ id }) => id),
            ['b']
        );
    });
});
