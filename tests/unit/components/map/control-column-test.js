import { module, test } from 'qunit';
import { PANEL_KEYS, boundsOf, panelForKey } from '@fleetbase/fleetops-engine/components/map/control-column';

const key = (k, extra = {}) => ({ key: k, target: { tagName: 'DIV' }, ...extra });

module('Unit | Component | map/control-column', function () {
    test('O toggles active orders, L scope and Shift+L layers', function (assert) {
        assert.deepEqual(PANEL_KEYS, { o: 'orders', l: 'scope', L: 'layers' });
        assert.strictEqual(panelForKey(key('o')), 'orders');
        assert.strictEqual(panelForKey(key('l')), 'scope');
        assert.strictEqual(panelForKey(key('L', { shiftKey: true })), 'layers');
        assert.strictEqual(panelForKey(key('x')), null);
    });

    test('no panel key while typing, with a modifier, or once handled', function (assert) {
        assert.strictEqual(panelForKey(key('o', { target: { tagName: 'INPUT' } })), null);
        assert.strictEqual(panelForKey(key('o', { target: { tagName: 'TEXTAREA' } })), null);
        assert.strictEqual(panelForKey(key('o', { target: { isContentEditable: true } })), null);
        assert.strictEqual(panelForKey(key('o', { metaKey: true })), null);
        assert.strictEqual(panelForKey(key('o', { ctrlKey: true })), null);
        assert.strictEqual(panelForKey(key('o', { altKey: true })), null);
        assert.strictEqual(panelForKey(key('o', { defaultPrevented: true })), null);
        assert.strictEqual(panelForKey(null), null);
    });

    test('fit all bounds every positioned record and skips 0,0', function (assert) {
        const records = [{ location: { coordinates: [103.8, 1.3] } }, { latitude: 1.4, longitude: 103.9 }, { location: { coordinates: [0, 0] } }, { latitude: 'x', longitude: 1 }];

        assert.deepEqual(boundsOf(records), [
            [1.3, 103.8],
            [1.4, 103.9],
        ]);
        assert.strictEqual(boundsOf([{ location: { coordinates: [0, 0] } }]), null);
        assert.strictEqual(boundsOf(), null);
    });
});
