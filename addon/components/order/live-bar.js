import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { rawTimeout, task } from 'ember-concurrency';
import { OrderDispatch, clock, toDate } from '../../utils/order-dispatch';
import { liveBar, thinned } from '../../utils/order-details';

/** A whole trip replays in about this long. */
const REPLAY_MS = 40 * 1000;
const FOLLOW_MS = 1500;
/** The driver may be this far from the middle of what is in view before the map moves. */
const FOLLOW_SLACK = 60;
const FOLLOW_ZOOM = 15;

const CAR = `data:image/svg+xml,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28 28"><circle cx="14" cy="14" r="12" fill="#0f172a" stroke="#fff" stroke-width="2.5"/><path d="M14 7l5 12-5-2.6L9 19z" fill="#fff"/></svg>'
)}`;

/**
 * `Order::LiveBar`: along the bottom of the map for as long as the order is open. Under way, it
 * says how far the order is and what is left, and keeps the map on the driver when asked. Before
 * and after, it says when it starts and how it went. ▶ replays where the driver really was.
 *
 * @arg order
 * @arg stops From `stopRows` in utils/order-details
 * @arg now
 * @arg isClosed
 * @arg isShort A fly-out is open: less room
 * @arg isZoomed The map shows one stop
 * @arg onWholeRoute
 */
export default class OrderLiveBarComponent extends Component {
    @service fetch;
    @service mapManager;
    @service notifications;
    @service positionPlayback;
    @tracked isFollowing = false;
    @tracked positions = null;
    /** Where the replay is, from 0 to 1, and the time there; null while it is not on. */
    @tracked replay = null;

    host = document.querySelector('.fb-canvas:not([data-console-layout="pane"])');
    replayId = `order-replay:${this.args.order.id}`;

    willDestroy() {
        super.willDestroy(...arguments);
        this.#endReplay();
    }

    get order() {
        return this.args.order;
    }

    get driver() {
        return this.order.driver_assigned ?? null;
    }

    get bar() {
        return liveBar(this.order, new OrderDispatch(this.order), this.args.stops, { isClosed: this.args.isClosed, now: this.args.now });
    }

    get isReplaying() {
        return this.replay !== null;
    }

    get isPlaying() {
        return this.isReplaying && this.positionPlayback.isPlaying;
    }

    /** There is a trip to replay once the driver has set off. */
    get canReplay() {
        return Boolean(this.driver?.id && this.order.id) && this.bar.mode !== 'before';
    }

    get canFollow() {
        return this.bar.mode === 'live' && Boolean(this.driver);
    }

    get label() {
        return this.isReplaying ? `Replay, ${this.replay.time ?? ''}` : this.bar.label;
    }

    get trackStyle() {
        const at = this.isReplaying ? this.replay.at : this.bar.at;
        return `--at:${Math.round((at ?? 0) * 1000) / 10}%`;
    }

    get hasTrack() {
        return this.isReplaying || (this.bar.mode !== 'before' && this.bar.at !== null);
    }

    get facts() {
        return this.bar.facts.map((fact) => ({ ...fact, label: this.args.isShort ? (fact.short ?? fact.label) : fact.label }));
    }

    // Replay

    @action togglePlay() {
        if (this.isPlaying) {
            this.positionPlayback.pause();
            return;
        }
        if (this.isReplaying) {
            this.positionPlayback.play();
            return;
        }
        this.startReplay.perform();
    }

    /** Where on the trip was clicked: the replay goes there. */
    @action seek(event) {
        if (!this.isReplaying) {
            return;
        }
        const { left, width } = event.currentTarget.getBoundingClientRect();
        const at = Math.min(1, Math.max(0, (event.clientX - left) / width));
        const times = this.positions.map(({ time }) => time);
        const wanted = times[0] + at * (times.at(-1) - times[0]);
        const index = times.findIndex((time) => time >= wanted);
        this.positionPlayback.jumpToPosition(index < 0 ? times.length - 1 : index);
    }

    @action endReplay() {
        this.#endReplay();
    }

    @task({ drop: true }) *startReplay() {
        try {
            const positions = yield this.loadPositions();
            if (positions.length < 2) {
                this.notifications.info('No trip was recorded for this order.');
                return;
            }
            this.isFollowing = false;
            this.positions = positions;
            const [first] = positions;
            yield this.mapManager.addMarker(this.replayId, first.latitude, first.longitude, { iconUrl: CAR, iconSize: [28, 28], iconAnchor: [14, 14], title: 'Replay', zIndexOffset: 3000 });
            // One driver on the map at a time.
            this.mapManager.setMarkerVisible(this.driver.id, false);
            this.positionPlayback.reset();
            this.positionPlayback.initialize({
                subject: { id: this.replayId },
                positions,
                speed: Math.max(1, (positions.at(-1).time - first.time) / REPLAY_MS),
                callback: this.onReplay,
                follow: false,
            });
            this.replay = { at: 0, time: clock(first.time) };
            this.positionPlayback.play();
        } catch (error) {
            this.#endReplay();
            this.notifications.serverError(error);
        }
    }

    onReplay = ({ type, position }) => {
        if (this.isDestroying || !this.positions) {
            return;
        }
        if (type === 'complete') {
            this.#endReplay();
            return;
        }
        const start = this.positions[0].time;
        const span = this.positions.at(-1).time - start;
        this.replay = { at: span > 0 ? (position.time - start) / span : 1, time: clock(position.time) };
    };

    /** Where the driver was on this order, oldest first. Read plainly: a trip is thousands of them. */
    async loadPositions() {
        const response = await this.fetch.get('positions', { subject_uuid: this.driver.id, order_uuid: this.order.id, sort: 'created_at', limit: -1 });
        const positions = (Array.isArray(response) ? response : (response?.positions ?? []))
            .map((position) => {
                // GeoJSON: the longitude comes first.
                const [longitude, latitude] = position.coordinates?.coordinates ?? [position.longitude, position.latitude];
                return {
                    latitude: Number(latitude),
                    longitude: Number(longitude),
                    heading: Number(position.heading) || 0,
                    created_at: position.created_at,
                    time: toDate(position.created_at)?.getTime() ?? NaN,
                };
            })
            .filter(({ latitude, longitude, time }) => Number.isFinite(time) && Number.isFinite(latitude) && Number.isFinite(longitude) && (latitude !== 0 || longitude !== 0))
            .sort((a, b) => a.time - b.time);
        return thinned(positions);
    }

    #endReplay() {
        if (this.positions) {
            this.positionPlayback.reset();
            this.mapManager.removeMarker(this.replayId);
            if (this.driver) {
                this.mapManager.setMarkerVisible(this.driver.id, true);
            }
        }
        if (!this.isDestroying) {
            this.positions = null;
            this.replay = null;
        }
    }

    // Following

    @action toggleFollow() {
        this.isFollowing = !this.isFollowing;
        if (this.isFollowing) {
            this.#endReplay();
            this.follow.perform();
        }
    }

    @action wholeRoute() {
        this.isFollowing = false;
        this.args.onWholeRoute?.();
    }

    /** Opening a stop takes the map there: it stops following. */
    @action onZoomed() {
        if (this.args.isZoomed) {
            this.isFollowing = false;
        }
    }

    @task({ restartable: true }) *follow() {
        if (!this.mapManager.showInView(this.driver, { zoom: FOLLOW_ZOOM })) {
            this.isFollowing = false;
            this.notifications.info('The driver’s location is not known yet.');
            return;
        }
        while (this.isFollowing && !this.isDestroying) {
            yield rawTimeout(FOLLOW_MS);
            this.#keepInView();
        }
    }

    /** Moves the map only when the driver is well off the middle of the part in view. */
    #keepInView() {
        const box = this.isFollowing ? this.mapManager.markerBox(this.driver.id) : null;
        const area = box && this.mapManager.viewArea();
        const stretch = area && this.mapManager.visibleStretch();
        if (!stretch) {
            return;
        }
        const map = document.querySelector('.fleetops-backdrop-live-map-inner')?.getBoundingClientRect() ?? area;
        const dx = map.left + (box.left + box.right) / 2 - stretch.x;
        const dy = map.top + (box.top + box.bottom) / 2 - stretch.y;
        if (Math.abs(dx) > FOLLOW_SLACK || Math.abs(dy) > FOLLOW_SLACK) {
            this.mapManager.panBy(dx, dy);
        }
    }
}
