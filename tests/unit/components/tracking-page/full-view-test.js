import { module, test } from 'qunit';
import FullViewComponent from '@fleetbase/fleetops-engine/components/tracking-page/full-view';

module('Unit | Component | tracking-page/full-view', function () {
    // Built without the constructor, which needs the component manager: only what it says is read.
    const says = (data) => {
        const view = Object.create(FullViewComponent.prototype, {
            args: { value: { data } },
            intl: { value: { t: (key, values) => [key.replace('tracking-page.page.', ''), values?.window].filter(Boolean).join(': '), primaryLocale: 'en-us' } },
            selectedStopId: { value: null },
        });
        return [view.headline, view.subline];
    };

    test('an order on its way with no arrival time is not said to be waiting to leave', function (assert) {
        assert.deepEqual(says({ stage: 'in_transit' }), ['headline-in-transit', 'sub-in-transit']);
        assert.deepEqual(says({ stage: 'in_transit', status: { delayed: true } }), ['headline-delayed', 'sub-in-transit']);
        assert.deepEqual(says({ stage: 'preparing' }), ['headline-preparing', 'sub-preparing']);
        assert.deepEqual(says({ stage: 'dispatched' }), ['headline-dispatched', 'sub-dispatched']);
    });

    test('its delivery window is said when it has one', function (assert) {
        const [, subline] = says({ stage: 'in_transit', time_window: { start: '2026-05-05T03:00:00Z', end: '2026-05-05T05:00:00Z' } });

        assert.true(subline.startsWith('sub-window: '), subline);
    });
});
