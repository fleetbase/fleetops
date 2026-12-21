import { module, test } from 'qunit';
import { codeFrom, correctionCards, missingFrom, saveLabel, shortLine, stepCards } from '@fleetbase/fleetops-engine/utils/activity-steps';

const line = (now, codes) => codes.map((code, index) => ({ code, label: code, state: index < now ? 'done' : index === now ? 'now' : 'ahead' }));
const answer = {
    is_finished: false,
    by_stop: true,
    steps: [
        { code: 'arrived', status: 'Arrived', effects: [{ icon: 'clock', text: 'x' }] },
        { code: 'completed', status: 'Order Completed', complete: true, require_pod: true },
    ],
    attempt: { allowed: true, effects: [] },
};

module('Unit | Utility | activity-steps', function () {
    test('a long flow keeps its ends and what is around the order', function (assert) {
        const codes = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];
        assert.deepEqual(
            shortLine(line(4, codes)).map(({ code }) => code),
            ['a', 'd', 'e', 'f', 'h']
        );
        assert.deepEqual(
            shortLine(line(0, codes)).map(({ code }) => code),
            ['a', 'b', 'c', 'd', 'h']
        );
        assert.deepEqual(
            shortLine(line(7, codes)).map(({ code }) => code),
            ['a', 'e', 'f', 'g', 'h']
        );
        assert.strictEqual(shortLine(line(1, codes.slice(0, 4))).length, 4);
    });

    test('it offers the next steps, a failed attempt and something else', function (assert) {
        assert.deepEqual(
            stepCards(answer).map(({ key }) => key),
            ['step:arrived', 'step:completed', 'attempt', 'own']
        );
        assert.deepEqual(
            stepCards({ ...answer, attempt: { allowed: false }, own_allowed: false }).map(({ key }) => key),
            ['step:arrived', 'step:completed']
        );
        assert.deepEqual(stepCards({ is_finished: true }), []);
    });

    test('it says what is missing, and what the button does', function (assert) {
        const [arrived, completed, attempt, own] = stepCards(answer);
        assert.strictEqual(missingFrom(arrived, {}), null);
        assert.strictEqual(saveLabel(arrived, {}), 'Mark as arrived');
        assert.strictEqual(missingFrom(completed, { photos: 0 }), 'A photo is needed first');
        assert.strictEqual(missingFrom(completed, { photos: 1 }), null);
        assert.strictEqual(missingFrom(completed, { photos: 0, skipsProof: true }), null);
        assert.strictEqual(saveLabel(completed, { skipsProof: true }), 'Mark as completed, without proof');
        assert.strictEqual(missingFrom(attempt, {}), 'Say what went wrong');
        assert.strictEqual(missingFrom(own, { status: ' ' }), 'Give it a status');
        assert.strictEqual(missingFrom(own, { status: 'Lift', isEarlier: true }), 'Give the time');
        assert.strictEqual(codeFrom('Waiting for the lift!'), 'waiting_for_the_lift');
    });

    test('a finished order goes back to its last stop first', function (assert) {
        const cards = correctionCards(
            {
                corrections: [
                    { code: 'enroute', label: 'Enroute' },
                    { code: 'canceled', label: 'Canceled' },
                ],
            },
            [{}, {}, { label: '3', name: 'Alexandra' }]
        );
        assert.strictEqual(cards[0].line, 'Go back to stop 3, Alexandra');
        assert.strictEqual(cards[1].line, 'It should not have been delivered');
    });
});
