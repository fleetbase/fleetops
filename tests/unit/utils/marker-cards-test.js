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
        this.cards.dispose();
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

    test('a marker may say itself what it shows, read again each time', function (assert) {
        const { cards } = this;
        let name = 'Stop 1';
        this.at.s1 = 700;
        cards.addCard('s1', () => ({ name }));
        name = 'Stop 2';
        cards.click('s1');

        assert.strictEqual(cards.open.entry.card.name, 'Stop 2');
        assert.true(cards.isPinned);
    });

    test('a marker with a click of its own runs it, and shows its card by resting on it', async function (assert) {
        const { cards } = this;
        let clicks = 0;
        this.at.s1 = 700;
        cards.addCard('s1', { name: 'Stop 1', onClick: () => clicks++ });
        cards.click('s1');
        assert.strictEqual(clicks, 1);
        assert.strictEqual(cards.open, null);

        cards.enter('s1');
        await wait(CARD_HOVER_MS + 50);
        assert.strictEqual(cards.open.entry.id, 's1');
    });

    test('a marker standing in for a driver shows that driver', function (assert) {
        const { cards } = this;
        this.at['route:driver'] = 700;
        cards.addCard('route:driver', { record: { id: 'd9' }, type: 'driver' });
        cards.click('route:driver');

        assert.strictEqual(cards.open.entry.type, 'driver');
        assert.strictEqual(cards.open.entry.record.id, 'd9');
    });

    test('a label-only marker never opens a card, nor is it listed in a stack', async function (assert) {
        const { cards } = this;
        this.at.l1 = 400;
        cards.addCard('l1', { name: 'Route', labelOnly: true });
        cards.enter('l1');
        await wait(CARD_HOVER_MS + 50);
        cards.click('l1');
        assert.strictEqual(cards.open, null);

        cards.leave();
        cards.enter('v2');
        assert.deepEqual(
            cards.hovered.stack.map(({ id }) => id),
            ['v2', 'v3']
        );
    });

    test('an area labels where the pointer is and opens only on a click, which the map hears too', async function (assert) {
        const { cards } = this;
        cards.add('zone', { id: 'z1' });
        cards.moveTo('z1', { lat: 1, lng: 1 });
        const target = cards.hovered;
        cards.moveTo('z1', { lat: 2, lng: 2 });
        assert.strictEqual(cards.hovered, target, 'the label follows without being drawn again');
        assert.deepEqual(target.at, { lat: 2, lng: 2 });
        await wait(CARD_HOVER_MS + 50);
        assert.strictEqual(cards.open, null);

        const originalEvent = {};
        cards.click('z1', { lat: 2, lng: 2 }, originalEvent);
        cards.mapClicked({ originalEvent });
        assert.strictEqual(cards.open.entry.id, 'z1');

        cards.mapClicked({ originalEvent: {} });
        assert.strictEqual(cards.open, null);
    });

    test('a marker taken off takes its card with it', function (assert) {
        const { cards } = this;
        cards.click('v2');
        cards.remove('v2');
        assert.strictEqual(cards.open, null);
        assert.false(cards.show('v2'));
    });
});
