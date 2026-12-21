import { module, test } from 'qunit';
import { captionSides } from '@fleetbase/fleetops-engine/utils/marker-captions';

const marker = (x, y) => ({ left: x - 16, right: x + 16, top: y - 16, bottom: y + 16 });
const size = { width: 100, height: 30 };

module('Unit | Utility | marker-captions', function () {
    test('a caption takes the first side that covers nothing, or none', function (assert) {
        assert.deepEqual(captionSides([{ marker: marker(200, 200), size }]), ['right']);
        assert.deepEqual(
            captionSides([
                { marker: marker(200, 200), size },
                { marker: marker(260, 200), size },
            ]),
            ['left', 'right']
        );
        const walls = [{ left: 0, top: 0, right: 1000, bottom: 1000 }];
        assert.deepEqual(captionSides([{ marker: marker(200, 200), size }], walls), [null]);
    });
});
