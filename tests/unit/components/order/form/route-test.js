import { module, test } from 'qunit';
import OrderFormRouteComponent from '@fleetbase/fleetops-engine/components/order/form/route';

module('Unit | Component | order/form/route', function () {
    test('a route that cannot be worked out is said', async function (assert) {
        const warnings = [];
        const order = { public_id: 'order_a', status: 'created' };
        // Built without the constructor, which needs the component manager: only the drawing is run.
        const form = Object.create(OrderFormRouteComponent.prototype, {
            args: { value: { resource: order } },
            coordinates: {
                value: [
                    [1.3, 103.9],
                    [1.4, 103.8],
                ],
            },
            places: { value: [] },
            routingControl: { value: null, writable: true },
            intl: { value: { t: (key) => key } },
            routeEngine: { value: { getDisplayEngine: (name) => name } },
            notifications: { value: { warning: (message) => warnings.push(message) } },
            mapManager: {
                value: {
                    replaceRoutingControl: async (_waypoints, _control, options) => {
                        options.onRoutingError?.(new Error('no route'));
                        return null;
                    },
                },
            },
        });

        await form.previewRoute();

        assert.deepEqual(warnings, ['live-map.route-not-drawn']);
    });
});
