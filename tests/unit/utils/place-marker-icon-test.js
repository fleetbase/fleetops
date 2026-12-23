import { module, test } from 'qunit';
import placeMarkerIcon, { isDefaultPlaceAvatar } from '@fleetbase/fleetops-engine/utils/place-marker-icon';
import { placeMarkerStyle, placeMarkerSvg, placeMarkerUrl, DEFAULT_MARKER_COLOR } from '@fleetbase/fleetops-engine/utils/place-marker-svg';

module('Unit | Utility | place-marker-icon', function () {
    test('the stock building avatar, or none, is the default', function (assert) {
        assert.true(isDefaultPlaceAvatar(null));
        assert.true(isDefaultPlaceAvatar('https://flb-assets.s3-ap-southeast-1.amazonaws.com/static/place-icons/basic-building.png'));
        assert.true(isDefaultPlaceAvatar('https://cdn.example.com/static/place-icons/basic-building.png?v=2'));
        assert.false(isDefaultPlaceAvatar('https://cdn.example.com/uploads/warehouse.png'));
    });

    test('a place without an avatar of its own gets the tile marker, anchored at its point', function (assert) {
        const icon = placeMarkerIcon({ avatar_url: null });
        assert.true(icon.iconUrl.startsWith('data:image/svg+xml'));
        assert.deepEqual(icon.iconSize, [23, 30]);
        assert.deepEqual(icon.iconAnchor, [12, 30]);
        assert.deepEqual(icon.popupAnchor, [0, -30]);
        assert.deepEqual(placeMarkerIcon({}, { scale: 1.5 }).iconSize, [35, 44]);
        assert.deepEqual(placeMarkerIcon({ meta: { marker: { shape: 'badge' } } }).iconSize, [25, 30]);
    });

    test('a place with its own avatar keeps it at the given size', function (assert) {
        assert.deepEqual(placeMarkerIcon({ avatar_url: '/a.png' }, { size: 40 }), { iconUrl: '/a.png', iconSize: [40, 40] });
        assert.deepEqual(placeMarkerIcon({ avatar_url: '/a.png' }).iconSize, [16, 16]);
    });
});

module('Unit | Utility | place-marker-svg', function () {
    test('a place uses its own marker choice, else the tile with a glyph for its type', function (assert) {
        assert.deepEqual(placeMarkerStyle(null), { shape: 'tile', glyph: 'building', color: DEFAULT_MARKER_COLOR });
        assert.strictEqual(placeMarkerStyle({ type: 'Cross-dock warehouse' }).glyph, 'warehouse');
        assert.strictEqual(placeMarkerStyle({ type: 'retail store' }).glyph, 'store');
        assert.strictEqual(placeMarkerStyle({ type: 'residence' }).glyph, 'home');
        assert.deepEqual(placeMarkerStyle({ type: 'store', meta: { marker: { shape: 'badge', glyph: 'flag', color: '#e11d48' } } }), {
            shape: 'badge',
            glyph: 'flag',
            color: '#e11d48',
        });
        assert.deepEqual(placeMarkerStyle({ meta: { marker: { shape: 'star', glyph: 'nope', color: 'red' } } }), { shape: 'tile', glyph: 'building', color: DEFAULT_MARKER_COLOR });
    });

    test('the SVG draws the shape, the glyph in the darker shade, and a gradient from the colour', function (assert) {
        const tile = placeMarkerSvg({ shape: 'tile', glyph: 'building', color: '#ffffff' });
        assert.true(tile.includes('width="30" height="38"'));
        assert.true(tile.includes('rx="6.5"'));
        assert.true(tile.includes('stop-color="#c7c7c7"'), 'the lower stop is 22% darker');
        assert.false(tile.includes('{c}'));
        const badge = placeMarkerSvg({ shape: 'badge', glyph: 'dot', color: '#fff' });
        assert.true(badge.includes('<circle cx="16" cy="15" r="11"'));
        assert.true(badge.includes('stop-color="#c7c7c7"'), 'a 3-digit colour is expanded');
        assert.true(placeMarkerSvg().includes('width="30"'), 'defaults to the tile');
        assert.true(placeMarkerSvg({ shape: 'odd', glyph: 'odd' }).includes('width="30"'));
    });

    test('the data URL is shared by every place with the same style', function (assert) {
        const style = { shape: 'badge', glyph: 'store', color: '#16a34a' };
        assert.strictEqual(placeMarkerUrl(style), placeMarkerUrl({ ...style }));
        assert.notStrictEqual(placeMarkerUrl(style), placeMarkerUrl({ ...style, glyph: 'home' }));
    });
});
