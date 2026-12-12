import { module, test } from 'qunit';
import placeMarkerIcon, { isDefaultPlaceAvatar, PLACE_MARKER_URL } from '@fleetbase/fleetops-engine/utils/place-marker-icon';

module('Unit | Utility | place-marker-icon', function () {
    test('the stock building avatar, or none, is the default', function (assert) {
        assert.true(isDefaultPlaceAvatar(null));
        assert.true(isDefaultPlaceAvatar('https://flb-assets.s3-ap-southeast-1.amazonaws.com/static/place-icons/basic-building.png'));
        assert.true(isDefaultPlaceAvatar('https://cdn.example.com/static/place-icons/basic-building.png?v=2'));
        assert.false(isDefaultPlaceAvatar('https://cdn.example.com/uploads/warehouse.png'));
    });

    test('a place without an avatar of its own gets the pin, anchored at its point', function (assert) {
        assert.deepEqual(placeMarkerIcon({ avatar_url: null }), {
            iconUrl: PLACE_MARKER_URL,
            iconSize: [22, 28],
            iconAnchor: [11, 28],
            popupAnchor: [0, -28],
            tooltipAnchor: [0, -17],
        });
        assert.deepEqual(placeMarkerIcon({}, { scale: 1.5 }).iconSize, [33, 42]);
    });

    test('a place with its own avatar keeps it at the given size', function (assert) {
        assert.deepEqual(placeMarkerIcon({ avatar_url: '/a.png' }, { size: 40 }), { iconUrl: '/a.png', iconSize: [40, 40] });
        assert.deepEqual(placeMarkerIcon({ avatar_url: '/a.png' }).iconSize, [16, 16]);
    });
});
