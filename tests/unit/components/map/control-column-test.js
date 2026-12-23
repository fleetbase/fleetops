import { module, test } from 'qunit';
import { PANEL_KEYS, boundsOf, edgeStrip, escapeClosesLayers, panelForKey, sheetInset } from '@fleetbase/fleetops-engine/components/map/control-column';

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

    test('Escape closes Layers, unless a menu or dialog over it has focus', function (assert) {
        const within = (selector) => ({ closest: (owners) => (owners.split(', ').includes(selector) ? {} : null) });

        assert.true(escapeClosesLayers({ key: 'Escape', target: within('nothing') }));
        assert.true(escapeClosesLayers({ key: 'Escape', target: document.body }));
        assert.false(escapeClosesLayers({ key: 'Escape', target: within('[role="menu"]') }), "a row's ⋯ menu");
        assert.false(escapeClosesLayers({ key: 'Escape', target: within('.modal') }), 'Edit details');
        assert.false(escapeClosesLayers({ key: 'Escape', target: within('[role="dialog"]') }));
        assert.false(escapeClosesLayers({ key: 'Enter', target: document.body }));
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

module('Unit | Component | map/control-column · sheet inset', function (hooks) {
    hooks.beforeEach(function () {
        this.container = document.createElement('div');
        Object.assign(this.container.style, { position: 'fixed', left: '0px', top: '0px', width: '1000px', height: '600px' });
        document.body.appendChild(this.container);
    });

    hooks.afterEach(function () {
        this.container.remove();
    });

    const sheet = (container, width, classes = '') => {
        const element = document.createElement('section');
        element.className = `fb-sheet is-right ${classes}`;
        Object.assign(element.style, { position: 'absolute', top: '0px', right: '12px', width: `${width}px`, height: '100px' });
        container.appendChild(element);
        return element;
    };

    test('a right-hand sheet pushes the panels in by its width and margin', function (assert) {
        assert.strictEqual(sheetInset(this.container), 0, 'no sheet, no inset');

        sheet(this.container, 500);
        assert.strictEqual(sheetInset(this.container), 512);

        sheet(this.container, 300);
        assert.strictEqual(sheetInset(this.container), 512, 'the widest sheet counts');
    });

    test('a sheet opened from inside a sheet counts', function (assert) {
        const outer = sheet(this.container, 400);
        sheet(outer, 600);

        assert.strictEqual(sheetInset(this.container), 624, 'the wider one inside pushes the panels further in');
    });

    test('a hidden sheet, or one nested deeper, does not count', function (assert) {
        sheet(this.container, 500, 'is-hidden');
        const inner = document.createElement('div');
        this.container.appendChild(inner);
        sheet(inner, 400);

        assert.strictEqual(sheetInset(this.container), 0);
        assert.strictEqual(sheetInset(null), 0);
    });

    test('edgeStrip reaches the screen edge across the canvas gutter', function (assert) {
        const controls = { top: 588, bottom: 837, right: 955 };
        assert.deepEqual(edgeStrip(controls, { right: 967 }, 979, 900, 0), { top: 572, bottom: 51, width: 48, gap: 12 }, 'from 24px inside the column out to the edge');
        assert.strictEqual(edgeStrip(controls, { right: 979 }, 979, 900, 0), null, 'the map already ends at the edge');
        assert.strictEqual(edgeStrip(controls, { right: 600 }, 979, 900, 0), null, 'the map ends well inside the screen');
        assert.strictEqual(edgeStrip(controls, { right: 967 }, 979, 900, 400), null, 'a sheet stands between the column and the edge');
    });
});
