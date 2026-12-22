import { module, test } from 'qunit';
import { markerBoxAt, placeMarkerCard, shiftIntoView } from '@fleetbase/fleetops-engine/utils/marker-card-placement';

const AREA = { left: 80, top: 70, right: 1200, bottom: 700 };
const CARD = { width: 288, height: 240 };

module('Unit | Utility | marker-card-placement', function () {
    test('a marker covers its picture, centred on its point or standing on it', function (assert) {
        assert.deepEqual(markerBoxAt({ x: 100, y: 100 }), { left: 90, top: 90, right: 110, bottom: 110, x: 100, y: 100 });
        assert.deepEqual(markerBoxAt({ x: 100, y: 100 }, [20, 30], [10, 30]), { left: 90, top: 70, right: 110, bottom: 100, x: 100, y: 85 });
    });

    test('a card goes above its marker, and below when the top is in the way', function (assert) {
        const above = placeMarkerCard(markerBoxAt({ x: 600, y: 500 }), CARD, AREA);
        assert.deepEqual(above, { side: 'above', left: 456, top: 240, arrow: 144 });

        const below = placeMarkerCard(markerBoxAt({ x: 600, y: 120 }), CARD, AREA);
        assert.deepEqual([below.side, below.top], ['below', 140]);
    });

    test('near a side edge it slides inside and its arrow stays on the marker', function (assert) {
        const placed = placeMarkerCard(markerBoxAt({ x: 130, y: 500 }), CARD, AREA);
        assert.deepEqual([placed.left, placed.arrow], [80, 50]);
    });

    test('with no room above or below it goes beside the marker', function (assert) {
        const low = { ...AREA, bottom: 330 };
        assert.strictEqual(placeMarkerCard(markerBoxAt({ x: 600, y: 200 }), CARD, low).side, 'right');
        assert.strictEqual(placeMarkerCard(markerBoxAt({ x: 1100, y: 200 }), CARD, low).side, 'left');
    });

    test('the map moves only as far as the card needs to clear a window', function (assert) {
        const stretch = { left: 80, right: 700 };
        assert.strictEqual(shiftIntoView(400, 288, stretch), 0, 'it already fits');
        assert.strictEqual(shiftIntoView(650, 288, stretch), -102);
        assert.strictEqual(shiftIntoView(650, 288, null), 0, 'nowhere to go');
    });
});
