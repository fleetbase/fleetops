/**
 * MovementTrackerService
 *
 * Handles real-time marker movement via SocketCluster events.
 * Refactored to use the provider-agnostic MapManagerService instead of
 * accessing Leaflet marker objects directly.
 *
 * The EventBuffer is preserved, but marker manipulation now goes through
 * `mapManager.updateMarkerPosition()` and `mapManager.setMarkerRotation()`
 * so it works with any map provider.
 *
 * Backward-compatible: the `model.leafletLayer` path is still tried as
 * a last resort so that existing code continues to work during migration.
 */
import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { task, timeout } from 'ember-concurrency';
import { debug } from '@ember/debug';
import { registerDestructor } from '@ember/destroyable';
import telemetryTimestamp from '../utils/telemetry-timestamp';
import getModelName from '@fleetbase/ember-core/utils/get-model-name';
import LeafletTrackingMarkerComponent from '../components/leaflet-tracking-marker';
import { recordReading } from '../utils/live-readings';

export class EventBuffer {
    @tracked events = [];
    @tracked waitTime = 1000 * 3;
    @tracked callback;
    @tracked intervalId;
    @tracked model;

    /** @type {import('./map-manager').default|null} */
    mapManager = null;
    latestPositionAt = null;

    constructor(model, { callback = null, waitTime = 1000 * 3, mapManager = null }) {
        this.model = model;
        this.callback = callback;
        this.waitTime = waitTime;
        this.mapManager = mapManager;
        const initialPosition = telemetryTimestamp(model?.telematics?.last_event_at);
        this.latestPositionAt = Number.isFinite(initialPosition) ? initialPosition : null;
    }

    /**
     * Resolve the marker id for the tracked model.
     * @returns {string|null}
     */
    #getMarkerId() {
        return this.model?.id ?? null;
    }

    /**
     * Calculate distance in metres between two positions.
     * Uses the adapter when available, falls back to Haversine.
     *
     * @param {{ lat: number, lng: number }} prev
     * @param {number[]} nextLatLng - [lat, lng]
     * @returns {number}
     */
    #calcDistance(prev, nextLatLng) {
        if (this.mapManager) {
            return this.mapManager.distanceBetween(prev.lat, prev.lng, nextLatLng[0], nextLatLng[1]);
        }
        const R = 6371000;
        const dLat = ((nextLatLng[0] - prev.lat) * Math.PI) / 180;
        const dLng = ((nextLatLng[1] - prev.lng) * Math.PI) / 180;
        const a = Math.sin(dLat / 2) ** 2 + Math.cos((prev.lat * Math.PI) / 180) * Math.cos((nextLatLng[0] * Math.PI) / 180) * Math.sin(dLng / 2) ** 2;
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    start() {
        this.intervalId = setInterval(() => {
            const bufferReady = this.process.isIdle && this.events.length > 0;
            if (bufferReady) {
                this.process.perform();
            }
        }, this.waitTime);
    }

    stop() {
        clearInterval(this.intervalId);
    }

    clear() {
        this.events = [];
    }

    add(event) {
        this.events = [...this.events, event];
    }

    removeByIndex(index) {
        this.events = this.events.filter((_, i) => i !== index);
    }

    remove(event) {
        this.events = this.events.filter((e) => e !== event);
    }

    @task *process() {
        debug('Processing movement tracker event buffer.');

        const eventsToProcess = [...this.events];
        this.events = [];

        eventsToProcess.sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
        debug(`[MovementTracker EventBuffer processing ${eventsToProcess.length} events]`);

        for (const output of eventsToProcess) {
            const { event, data } = output;
            if (data?.additionalData?.position_at) {
                const observedAt = telemetryTimestamp(data.additionalData.position_at);
                if (!Number.isFinite(observedAt) || (this.latestPositionAt !== null && observedAt < this.latestPositionAt)) continue;
                this.latestPositionAt = observedAt;
                this.model?.setProperties?.({ location: data.location, speed: data.speed, heading: data.heading });
            }
            // What the marker's card shows. The time is ours when the event has none: the server's has no zone.
            recordReading(this.model, { speed: data?.speed, heading: data?.heading, at: data?.additionalData?.position_at });

            // Resolve marker via adapter (provider-agnostic) or Leaflet fallback
            const markerId = this.#getMarkerId();
            const hasAdapterMarker = markerId && this.mapManager?.hasMarker(markerId);
            const leafletMarker = !hasAdapterMarker ? this.model?.leafletLayer || this.model?._layer || this.model?._marker : null;

            if (!hasAdapterMarker && (!leafletMarker || !leafletMarker._map)) {
                debug('No marker or marker not on map yet');
                continue;
            }

            debug(`${event} - ${data.id} ${data.additionalData?.index ? '#' + data.additionalData?.index : ''} (${output.created_at}) [ ${data.location.coordinates.join(' ')} ]`);

            // GeoJSON -> [lat, lng]
            const [lng, lat] = data.location.coordinates;
            const nextLatLng = [lat, lng];

            // Calculate distance for animation duration
            let meters = 0;
            if (hasAdapterMarker) {
                const adapterCenter = this.mapManager.getCenter?.();
                if (adapterCenter) meters = this.#calcDistance(adapterCenter, nextLatLng);
            } else if (leafletMarker) {
                const map = leafletMarker._map;
                const prev = leafletMarker.getLatLng();
                meters = map ? map.distance(prev, nextLatLng) : prev.distanceTo(nextLatLng);
            }

            let mps = Number.isFinite(data.speed) && data.speed > 0 ? data.speed : null;
            const durationMs = mps ? Math.max(100, Math.min((meters / mps) * 1000, 500)) : 500;

            try {
                if (hasAdapterMarker) {
                    // ── Provider-agnostic path ─────────────────────────────
                    if (Number.isFinite(data.heading) && data.heading !== -1) {
                        this.mapManager.setMarkerRotation(markerId, data.heading);
                    }
                    this.mapManager.updateMarkerPosition(markerId, lat, lng, true, durationMs);
                } else if (leafletMarker) {
                    // ── Leaflet backward-compat path ───────────────────────
                    if (typeof leafletMarker.setRotationAngle === 'function' && Number.isFinite(data.heading) && data.heading !== -1) {
                        leafletMarker.setRotationAngle(data.heading);
                    }
                    if (typeof leafletMarker.slideTo === 'function') {
                        leafletMarker.slideTo(nextLatLng, { duration: durationMs });
                    } else {
                        leafletMarker.setLatLng(nextLatLng);
                    }
                }

                if (typeof this.callback === 'function') {
                    this.callback(output, { nextLatLng, duration: durationMs, mps });
                }

                yield timeout(durationMs + 50);
            } catch (err) {
                debug('MovementTracker EventBuffer error: ' + err.message);
            }
        }

        debug(`[MovementTracker EventBuffer finished processing ${eventsToProcess.length} events]`);
    }
}

/** The owner of a `track()` call that names none: kept until `closeChannels()`. */
const DEFAULT_OWNER = 'default';

export default class MovementTrackerService extends Service {
    @service socket;
    @service universe;
    @service mapManager;

    /**
     * One subscription per channel id, however many markers track the record:
     * `{ channel, consumer, model, owners, closed }`. A channel is released when
     * its last owner untracks it (A-8: subscriptions used to pile up, one per
     * marker and per viewport reload, and were never released).
     *
     * @type {Map<String, Object>}
     */
    subscriptions = new Map();
    @tracked buffers = new Map();
    reconnectConsumer;

    constructor() {
        super(...arguments);
        this.registerTrackingMarker();
        registerDestructor(this, () => {
            this.reconnectConsumer?.return?.();
            this.buffers.forEach((buffer) => buffer.stop());
        });
    }

    /** The channels currently tracked, one per channel id. */
    get channels() {
        return [...this.subscriptions.values()].map(({ channel }) => channel);
    }

    #getOwner(owner = null) {
        return owner ?? this.universe.getApplicationInstance() ?? getOwner(this);
    }

    #getBuffer(key, model, opts = {}) {
        let buf = this.buffers.get(key);
        if (!buf) {
            buf = new EventBuffer(model, { ...opts, mapManager: this.mapManager });
            buf.start();
            this.buffers.set(key, buf);
        }
        return buf;
    }

    #channelId(model, options = {}) {
        return options?.channelId ?? `${getModelName(model)}.${model.id}`;
    }

    registerTrackingMarker(_owner = null) {
        const owner = this.#getOwner(_owner);
        const emberLeafletService = owner.lookup('service:ember-leaflet');

        if (emberLeafletService) {
            const alreadyRegistered = emberLeafletService.components.find((registeredComponent) => registeredComponent.name === 'leaflet-tracking-marker');
            if (alreadyRegistered) return;

            // we then invoke the `registerComponent` method
            emberLeafletService.registerComponent('leaflet-tracking-marker', {
                as: 'tracking-marker',
                component: LeafletTrackingMarkerComponent,
            });
        }
    }

    closeChannels() {
        this.watchReconnect.cancelAll();
        this.reconnectConsumer?.return?.();
        for (const [channelId, subscription] of [...this.subscriptions]) {
            this.#release(channelId, subscription);
        }
        this.buffers.forEach((buffer) => buffer.stop());
        this.buffers.clear();
    }

    watch(models = []) {
        models.forEach((model) => {
            this.track(model);
        });
    }

    @task *watchReconnect() {
        this.reconnectConsumer = this.socket.instance().listener('connect').createConsumer();
        while (true) {
            const { done } = yield this.reconnectConsumer.next();
            if (done) break;
            // Refresh only the visible telemetry assets, with bounded request concurrency.
            const buffers = [...this.buffers.values()].filter((buffer) => buffer.model?.telematics?.last_event_at && typeof buffer.model?.reload === 'function');
            for (let i = 0; i < buffers.length; i += 5) {
                yield Promise.allSettled(
                    buffers.slice(i, i + 5).map(async (buffer) => {
                        const model = await buffer.model.reload();
                        buffer.clear();
                        buffer.add({
                            event: `${getModelName(model)}.location_changed`,
                            created_at: new Date().toISOString(),
                            data: {
                                id: model.id,
                                location: model.location,
                                speed: model.speed,
                                heading: model.heading,
                                additionalData: { position_at: model.telematics?.last_event_at },
                            },
                        });
                    })
                );
            }
        }
    }

    /**
     * Move the record's marker with the positions published on its channel.
     *
     * A record is subscribed once, however many times it is tracked: later calls
     * add their `owner` (a marker, say) to the subscription and point it at the
     * given record. Pass the same `owner` to `untrack()` when the marker goes;
     * calls without one keep the subscription until `closeChannels()`.
     *
     * @param {Object} model a driver or vehicle
     * @param {Object} [options] `channelId`, `owner`, and the event buffer's `callback` and `waitTime`
     */
    async track(model, options = {}) {
        // Create socket instance
        const socket = this.socket.instance();
        if (this.watchReconnect.isIdle) this.watchReconnect.perform();

        // Get model type and identifier
        const type = getModelName(model);
        const identifier = model.id;

        // Location events to listen for
        const locationEvents = [`${type}.location_changed`, `${type}.simulated_location_changed`, 'position.changed', 'position.simulated'];

        // Listen on the specific channel, once per channel id
        const channelId = this.#channelId(model, options);
        const owner = options?.owner ?? DEFAULT_OWNER;
        const existing = this.subscriptions.get(channelId);
        if (existing) {
            existing.owners.add(owner);
            existing.model = model;
            const buffer = this.buffers.get(channelId);
            if (buffer) buffer.model = model;
            return;
        }

        const channel = socket.subscribe(channelId);
        // A consumer of our own, so releasing it leaves anyone else reading the channel alone.
        const consumer = typeof channel.createConsumer === 'function' ? channel.createConsumer() : null;
        const subscription = { channel, consumer, model, owners: new Set([owner]), closed: false };
        this.subscriptions.set(channelId, subscription);

        // Debug output
        debug(`Tracking movement started for ${type} with id ${identifier}${options?.channelId ? ' on channel ' + channelId : ''}`, model);

        // Listen to the channel for events
        if (channel.state !== 'subscribed') await channel.listener('subscribe').once();
        if (subscription.closed) return;

        // Create event buffer for tracking model
        const eventBuffer = this.#getBuffer(channelId, subscription.model, options);

        // Get incoming data and console out
        (async () => {
            for await (let output of consumer ?? channel) {
                if (subscription.closed) break;

                const { event } = output;

                if (locationEvents.includes(event)) {
                    eventBuffer.add(output);
                    debug(`Socket Event : ${event} : Added to EventBuffer : ${JSON.stringify(output)}`);
                }
            }
        })();
    }

    /**
     * Stop tracking for one owner (see `track()`). The channel is released once
     * no owner is left.
     *
     * @param {Object} model
     * @param {Object} [options] the `channelId` and `owner` given to `track()`
     * @return {Boolean} whether the channel was released
     */
    untrack(model, options = {}) {
        if (!model) return false;

        const channelId = this.#channelId(model, options);
        const subscription = this.subscriptions.get(channelId);
        if (!subscription) return false;

        subscription.owners.delete(options?.owner ?? DEFAULT_OWNER);
        if (subscription.owners.size > 0) return false;

        this.#release(channelId, subscription);
        return true;
    }

    /**
     * Ends a subscription: its buffer stops, its consumer is killed, and the
     * channel is closed unless something else still reads it (the route driver
     * line, a socket service listener).
     */
    #release(channelId, subscription) {
        subscription.closed = true;
        subscription.owners.clear();
        if (this.subscriptions.get(channelId) === subscription) {
            this.subscriptions.delete(channelId);
        }

        const buffer = this.buffers.get(channelId);
        if (buffer) {
            buffer.stop();
            buffer.clear();
            this.buffers.delete(channelId);
        }

        const { channel, consumer } = subscription;
        let otherConsumers = 0;
        try {
            if (consumer && typeof channel.killOutputConsumer === 'function') {
                channel.killOutputConsumer(consumer.id);
                otherConsumers = channel.getOutputConsumerStatsList?.().length ?? 0;
            }
            if (otherConsumers === 0) {
                channel.close();
            }
        } catch (err) {
            debug(`[MovementTracker] releasing ${channelId}: ${err.message}`);
        }
    }
}
