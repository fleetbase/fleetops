import { module, test } from 'qunit';
import googleDarkMapStyles, { THEMED_MAP_TYPES, isThemedMapType } from '@fleetbase/fleetops-engine/utils/google-map-theme-styles';

module('Unit | Utility | google-map-theme-styles', function () {
    test('only roadmap and terrain take the theme', function (assert) {
        assert.deepEqual(THEMED_MAP_TYPES, ['roadmap', 'terrain']);
        assert.true(isThemedMapType('roadmap'));
        assert.true(isThemedMapType('terrain'));
        assert.false(isThemedMapType('satellite'));
        assert.false(isThemedMapType('hybrid'));
    });

    test('the dark styles take their colours from the palette', function (assert) {
        const palette = { land: [1, 2, 3], water: [4, 5, 6], road: [7, 8, 9], park: [10, 11, 12], label: [13, 14, 15], halo: [16, 17, 18], border: [19, 20, 21] };
        const styles = googleDarkMapStyles(palette);
        const find = (featureType, elementType) => styles.find((s) => s.featureType === featureType && s.elementType === elementType);

        assert.deepEqual(find('landscape', 'geometry').stylers, [{ color: '#010203' }]);
        assert.notOk(find(undefined, 'geometry'), 'no rule paints every geometry, which would draw the tile edges');
        assert.deepEqual(find('water', 'geometry').stylers, [{ color: '#040506' }]);
        assert.deepEqual(find('road', 'geometry').stylers, [{ color: '#070809' }]);
        assert.deepEqual(find('poi.park', 'geometry').stylers, [{ color: '#0a0b0c' }]);
    });

    test('without a palette it reads the dark tokens', function (assert) {
        const styles = googleDarkMapStyles();
        assert.ok(styles[0].stylers[0].color.match(/^#[0-9a-f]{6}$/));
    });
});
