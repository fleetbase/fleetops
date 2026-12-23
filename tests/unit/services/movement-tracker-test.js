import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

/** A socketcluster-like channel: each consumer is an async iterator the test never feeds. */
function fakeChannel(id, log) {
    let nextConsumerId = 1;
    const consumers = new Set();
    return {
        id,
        state: 'subscribed',
        closed: false,
        createConsumer() {
            const consumer = {
                id: nextConsumerId++,
                [Symbol.asyncIterator]() {
                    return { next: () => new Promise(() => {}), return: () => Promise.resolve({ done: true }) };
                },
            };
            consumers.add(consumer.id);
            return consumer;
        },
        killOutputConsumer(consumerId) {
            consumers.delete(consumerId);
            log.push(`kill ${id}#${consumerId}`);
        },
        getOutputConsumerStatsList() {
            return [...consumers].map((consumerId) => ({ id: consumerId }));
        },
        close() {
            this.closed = true;
            log.push(`close ${id}`);
        },
    };
}

module('Unit | Service | movement-tracker', function (hooks) {
    setupTest(hooks);

    test('it exists', function (assert) {
        let service = this.owner.lookup('service:movement-tracker');
        assert.ok(service);
    });

    test('closing channels ends the reconnect consumer with return()', function (assert) {
        const service = this.owner.lookup('service:movement-tracker');
        let ended = 0;
        // A socket stream consumer: it ends with return(), and has no close().
        service.reconnectConsumer = { return: () => ended++ };
        service.closeChannels();
        assert.strictEqual(ended, 1);

        service.reconnectConsumer = {};
        service.closeChannels();
        assert.ok(true, 'a consumer without return() is left alone');
    });

    module('tracking channels', function (hooks) {
        hooks.beforeEach(function () {
            const log = (this.log = []);
            const channels = (this.channels = new Map());

            class SocketStubService extends Service {
                instance() {
                    return {
                        subscribe(channelId) {
                            log.push(`subscribe ${channelId}`);
                            const channel = fakeChannel(channelId, log);
                            channels.set(channelId, channel);
                            return channel;
                        },
                        listener() {
                            return { createConsumer: () => ({ next: () => new Promise(() => {}), return() {} }) };
                        },
                    };
                }
            }

            this.owner.register('service:socket', SocketStubService);
            this.store = this.owner.lookup('service:store');
            this.driver = this.store.push({ data: { id: 'd1', type: 'driver', attributes: {} } });
        });

        test('a record is subscribed once, however many owners track it', async function (assert) {
            const service = this.owner.lookup('service:movement-tracker');

            await service.track(this.driver, { owner: 'marker-a' });
            await service.track(this.driver, { owner: 'marker-b' });
            await service.track(this.driver);

            assert.deepEqual(this.log, ['subscribe driver.d1'], 'one subscription for the record');
            assert.strictEqual(service.channels.length, 1);
            assert.deepEqual([...service.subscriptions.get('driver.d1').owners], ['marker-a', 'marker-b', 'default']);
            assert.ok(service.buffers.get('driver.d1'), 'the record has one event buffer');

            service.closeChannels();
        });

        test('untrack releases the channel only when its last owner goes', async function (assert) {
            const service = this.owner.lookup('service:movement-tracker');

            await service.track(this.driver, { owner: 'marker-a' });
            await service.track(this.driver, { owner: 'marker-b' });

            assert.false(service.untrack(this.driver, { owner: 'marker-a' }), 'another marker still reads it');
            assert.false(this.channels.get('driver.d1').closed);
            assert.false(service.untrack(this.driver, { owner: 'unknown' }), 'an owner that never tracked it changes nothing');

            assert.true(service.untrack(this.driver, { owner: 'marker-b' }), 'the last owner releases it');
            assert.deepEqual(this.log, ['subscribe driver.d1', 'kill driver.d1#1', 'close driver.d1']);
            assert.strictEqual(service.channels.length, 0);
            assert.notOk(service.buffers.has('driver.d1'), 'its buffer goes with it');

            assert.false(service.untrack(this.driver, { owner: 'marker-b' }), 'untracking again is a no-op');
            assert.false(service.untrack(null), 'no record, nothing to release');

            await service.track(this.driver, { owner: 'marker-a' });
            assert.strictEqual(this.log.filter((line) => line === 'subscribe driver.d1').length, 2, 'tracking again subscribes again');
            service.closeChannels();
        });

        test('a released channel another consumer still reads stays open', async function (assert) {
            const service = this.owner.lookup('service:movement-tracker');

            await service.track(this.driver, { owner: 'marker-a', channelId: 'route.r1' });
            // Something else (the route driver line) reads the same channel.
            this.channels.get('route.r1').createConsumer();

            assert.true(service.untrack(this.driver, { owner: 'marker-a', channelId: 'route.r1' }));
            assert.deepEqual(this.log, ['subscribe route.r1', 'kill route.r1#1'], 'only our consumer is killed');
            assert.false(this.channels.get('route.r1').closed);
        });

        test('closing channels releases every subscription, whoever owns it', async function (assert) {
            const service = this.owner.lookup('service:movement-tracker');
            const vehicle = this.store.push({ data: { id: 'v1', type: 'vehicle', attributes: {} } });

            await service.track(this.driver, { owner: 'marker-a' });
            await service.track(vehicle);

            service.closeChannels();

            assert.true(this.channels.get('driver.d1').closed);
            assert.true(this.channels.get('vehicle.v1').closed);
            assert.strictEqual(service.channels.length, 0);
            assert.strictEqual(service.buffers.size, 0);
        });
    });

    test('destroying the service ends the reconnect consumer', function (assert) {
        const service = this.owner.lookup('service:movement-tracker');
        let ended = 0;
        service.reconnectConsumer = { return: () => ended++ };
        service.destroy();
        return new Promise((resolve) => setTimeout(resolve, 0)).then(() => {
            assert.strictEqual(ended, 1);
        });
    });
});
