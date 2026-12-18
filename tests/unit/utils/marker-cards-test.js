import { module, test } from 'qunit';
import MarkerCards, { CARD_HOVER_MS, CARD_LEAVE_MS } from '@fleetbase/fleetops-engine/utils/marker-cards';

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

module('Unit | Utility | marker-cards', function (hooks) {
    hooks.beforeEach(function () {
        this.at = { v1: 100, v2: 400, v3: 404, d1: 100 };
        this.cards = new MarkerCards({ boxOf: (id) => (id in this.at ? { x: this.at[id], y: 100 } : null) });
        this.cards.add('vehicle', { id: 'v1' });
        this.cards.add('vehicle', { id: 'v2' });
        this.cards.add('vehicle', { id: 'v3' });
        this.cards.add('driver', { id: 'd1', vehicle_uuid: 'v1' });
    });

    hooks.afterEach(function () {
        this.cards.destroy();
    });

    test('pointing shows the label, resting a second shows the card, leaving closes it', async function (assert) {
        const { cards } = this;
        cards.enter('v1');
        assert.strictEqual(cards.hovered.entry.id, 'v1');
        assert.strictEqual(cards.open, null);

        await wait(CARD_HOVER_MS + 50);
        assert.strictEqual(cards.open.entry.id, 'v1');
        assert.strictEqual(cards.hovered, null, 'the card takes the place of the label');

        cards.leave();
        cards.hold();
        await wait(CARD_LEAVE_MS + 50);
        assert.ok(cards.open, 'the pointer reached the card');

        cards.release();
        await wait(CARD_LEAVE_MS + 50);
        assert.strictEqual(cards.open, null);
    });

    test('a clicked card stays, and hovering another marker only shows its label', async function (assert) {
        const { cards } = this;
        cards.click('v1');
        cards.leave();
        cards.enter('v2');
        await wait(CARD_HOVER_MS + 50);

        assert.strictEqual(cards.open.entry.id, 'v1');
        assert.strictEqual(cards.hovered.entry.id, 'v2');

        cards.click('v1');
        assert.strictEqual(cards.open, null, 'a second click closes it');
    });

    test('a click on a card opened by hovering keeps it', async function (assert) {
        const { cards } = this;
        cards.enter('v1');
        await wait(CARD_HOVER_MS + 50);
        cards.click('v1');

        assert.true(cards.isPinned);
        assert.strictEqual(cards.open.entry.id, 'v1');
    });

    test('markers on one spot are listed, but not a vehicle and its own driver', function (assert) {
        const { cards } = this;
        cards.click('v2');
        assert.deepEqual(
            cards.open.stack.map(({ id }) => id),
            ['v2', 'v3']
        );

        cards.pick(cards.open.stack[1]);
        assert.strictEqual(cards.open.entry.id, 'v3');
        assert.strictEqual(cards.open.stack, null);

        cards.click('v1');
        assert.strictEqual(cards.open.stack, null);
    });

    test('a marker that goes takes its card along', function (assert) {
        this.cards.click('v1');
        this.cards.remove('v1');
        assert.strictEqual(this.cards.open, null);
        assert.false(this.cards.show('v1'));
    });
});
