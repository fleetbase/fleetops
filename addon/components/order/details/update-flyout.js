import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action, get } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';
import config from 'ember-get-config';
import { clock } from '../../../utils/order-dispatch';
import { dayTime } from '../../../utils/order-details';
import { codeFrom, correctionCards, fieldTime, missingFrom, saveLabel, shortLine, stepCards, stopKey } from '../../../utils/activity-steps';

const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

/**
 * `Order::Details::UpdateFlyout`: what happened to the order, for which stop and when. It offers
 * only what may come next, asks for proof in the step that needs it, and says what the step does
 * before it is saved. A finished order can be put back to an earlier step.
 *
 * @arg order
 * @arg stops its rows (`stopRows`)
 * @arg stop the key of the stop to start on
 * @arg onSaved
 * @arg onClose
 */
export default class OrderDetailsUpdateFlyoutComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked answer = null;
    @tracked cardKey = null;
    @tracked chosenStopKey = null;
    @tracked photos = [];
    @tracked receivedBy = '';
    @tracked skipsProof = false;
    @tracked skipsInspection = false;
    @tracked reason = null;
    @tracked status = '';
    @tracked details = '';
    @tracked code = '';
    @tracked isEarlier = false;
    @tracked at = '';
    @tracked note = '';
    @tracked correctTo = null;
    @tracked now = new Date();

    photoTypes = PHOTO_TYPES.join(',');

    constructor() {
        super(...arguments);
        const stop = this.openStops.find(({ key }) => key === this.args.stop) ?? this.openStops.find(({ isNext }) => isNext) ?? this.openStops[0];
        this.chosenStopKey = stop?.key ?? null;
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.photos.forEach(({ url }) => URL.revokeObjectURL(url));
    }

    get openStops() {
        return (this.args.stops ?? []).filter(({ completed }) => !completed);
    }

    get stop() {
        return this.answer?.by_stop ? (this.args.stops.find(({ key }) => key === this.chosenStopKey) ?? null) : null;
    }

    get stopChoices() {
        return this.answer?.by_stop && this.openStops.length > 1 ? this.openStops.map((stop) => ({ ...stop, isOn: stop.key === this.chosenStopKey })) : [];
    }

    get line() {
        return shortLine(this.answer?.line);
    }

    get cards() {
        return stepCards(this.answer).map((card) => ({ ...card, isChosen: card.key === this.cardKey }));
    }

    get card() {
        return this.cards.find(({ isChosen }) => isChosen) ?? null;
    }

    get reasons() {
        return Object.entries(this.answer?.attempt?.reasons ?? {}).map(([key, label]) => ({ key, label, isOn: key === this.reason }));
    }

    get corrections() {
        return correctionCards(this.answer, this.args.stops).map((step) => ({ ...step, isChosen: step.code === this.correctTo }));
    }

    get correctionEffects() {
        const driver = this.args.order.driver_assigned?.name;
        return [
            { icon: 'wave-square', text: 'The correction is added to the activity with your name. Nothing is deleted.' },
            driver ? { icon: 'user', text: this.correctTo === 'canceled' ? `${driver} is told the order was canceled.` : `${driver} is told, and sees the order as open again.` } : null,
            this.args.order.purchase_rate_uuid || this.args.order.purchase_rate ? { icon: 'coins', text: 'An invoice already made is not changed. Check it yourself.' } : null,
        ].filter(Boolean);
    }

    get draft() {
        const { skipsProof, skipsInspection, reason, status, isEarlier, at } = this;
        return { photos: this.photos.length, skipsProof, skipsInspection, reason, status, isEarlier, at };
    }

    get missing() {
        return missingFrom(this.card, this.draft);
    }

    get saveLabel() {
        return saveLabel(this.card, this.draft);
    }

    get suggestedCode() {
        return codeFrom(this.status) || 'Made from the status';
    }

    get nowLabel() {
        return `Now, ${clock(this.now)}`;
    }

    get latest() {
        return fieldTime(this.now);
    }

    get earliest() {
        return this.answer?.not_before ? fieldTime(this.answer.not_before) : null;
    }

    get timeHint() {
        return this.answer?.not_before ? `After ${dayTime(this.answer.not_before, this.now)}, the last update.` : null;
    }

    @action chooseStop(key) {
        this.chosenStopKey = key;
        this.load.perform();
    }

    @action choose(key) {
        this.cardKey = key;
    }

    @action set(property, value) {
        this[property] = value;
    }

    @action write(property, event) {
        this[property] = event.target.value;
    }

    @action setEarlier(isEarlier) {
        this.now = new Date();
        this.isEarlier = isEarlier;
        if (isEarlier && !this.at) {
            this.at = fieldTime(this.now);
        }
    }

    @action addPhoto(file) {
        if (!PHOTO_TYPES.includes(file.type)) {
            this.notifications.warning('Add a photo: JPG, PNG, GIF or WebP.');
            return;
        }
        this.skipsProof = false;
        this.photos = [...this.photos, { file, name: file.name, url: URL.createObjectURL(file.file) }];
    }

    @action removePhoto(photo) {
        URL.revokeObjectURL(photo.url);
        this.photos = this.photos.filter((entry) => entry !== photo);
    }

    @task({ restartable: true }) *load() {
        const stop = this.args.stops.find(({ key }) => key === this.chosenStopKey);
        const key = stopKey(stop);
        try {
            this.answer = yield this.fetch.get(`orders/${this.args.order.id}/activity-steps`, key ? { waypoint: key } : {});
            this.now = new Date();
            if (!this.card) {
                this.cardKey = this.cards[0]?.key ?? null;
            }
            this.correctTo ??= this.corrections[0]?.code ?? null;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** The photos go up when the step is saved; those already up are not sent twice. */
    @task *uploadPhotos() {
        const headers = this.fetch.getHeaders();
        delete headers['Content-Type'];
        const subject = this.stop ? stopKey(this.stop) : null;
        const path = [`orders/${this.args.order.id}/capture-photo`, subject].filter(Boolean).join('/');
        const url = [get(config, 'API.host'), get(config, 'API.namespace'), path].filter(Boolean).join('/');
        const receivedBy = this.receivedBy.trim();
        for (const photo of this.photos) {
            if (!photo.proof) {
                const response = yield photo.file.upload(url, {
                    data: { remarks: receivedBy ? `Received by ${receivedBy}` : 'Verified by Photo', ...(receivedBy ? { 'data[received_by]': receivedBy } : {}) },
                    headers,
                    withCredentials: true,
                });
                const body = yield response.json();
                photo.proof = body.proof ?? body.data ?? body;
            }
        }
        return this.photos.at(-1)?.proof ?? null;
    }

    @task({ drop: true }) *save() {
        const { card } = this;
        const { order } = this.args;
        const about = {
            ...(this.stop ? { waypoint: stopKey(this.stop) } : {}),
            ...(this.isEarlier ? { occurred_at: new Date(this.at).toISOString() } : {}),
            ...(this.note.trim() ? { note: this.note.trim() } : {}),
        };
        try {
            let proof = null;
            if (card.kind === 'attempt') {
                yield this.fetch.post(`orders/${order.id}/delivery-attempts`, { ...about, reason: this.reason });
            } else {
                proof = card.takesProof && this.photos.length ? yield this.uploadPhotos.perform() : null;
                const activity =
                    card.kind === 'own'
                        ? { status: this.status.trim(), details: this.details.trim() || this.status.trim(), code: codeFrom(this.code) || codeFrom(this.status) }
                        : card.activity;
                yield this.fetch.patch(`orders/update-activity/${order.id}`, {
                    ...about,
                    activity,
                    proof: proof ? (proof.id ?? proof.public_id) : null,
                    bypass_proof: card.needsProof && this.skipsProof,
                    bypass_inspection: card.needsInspection && this.skipsInspection,
                });
            }
            this.notifications.success(
                card.kind === 'attempt'
                    ? 'The attempt was recorded. Choose what happens to the parcel.'
                    : `${this.stop ? `${this.stop.name}: ` : ''}${card.kind === 'own' ? this.status : card.title}.`
            );
            this.args.onSaved?.({ proofCreated: proof });
            this.args.onClose();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task({ drop: true }) *correct() {
        try {
            yield this.fetch.post(`orders/${this.args.order.id}/correct-activity`, { code: this.correctTo, reason: this.note.trim() });
            this.notifications.success(this.correctTo === 'canceled' ? 'The order is canceled.' : 'The order is open again.');
            this.args.onSaved?.();
            this.args.onClose();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
