import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/**
 * Failed deliveries on an order: why the driver could not deliver, what they did to show they
 * tried (calls, photos, note, where they were), what happened to the parcel, and, while an
 * attempt waits for dispatch (or after the driver chose), dispatch's answer.
 *
 * Read from `GET int/v1/orders/{id}/delivery-attempts`; dispatch answers with
 * `POST int/v1/orders/{id}/delivery-attempts/instruct`. The panel is not shown for an order
 * with no failed attempt.
 */
export default class OrderDetailsDeliveryAttemptsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked attempts = [];
    @tracked outcomes = {};
    @tracked answering = null;
    @tracked outcome = null;
    @tracked message = '';
    @tracked date = null;
    @tracked now = Date.now();

    #timer = null;

    constructor() {
        super(...arguments);
        this.load.perform();
        // The countdown to the organisation's fallback.
        this.#timer = setInterval(() => (this.now = Date.now()), 1000);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        clearInterval(this.#timer);
    }

    get hasAttempts() {
        return this.attempts.length > 0;
    }

    get rows() {
        return this.attempts.map((attempt) => {
            const deadline = attempt.decide_by ? Date.parse(attempt.decide_by) : NaN;
            const left = Number.isFinite(deadline) ? Math.max(0, Math.round((deadline - this.now) / 1000)) : null;
            const waiting = attempt.status === 'awaiting_dispatch';
            return {
                ...attempt,
                waiting,
                countdown: waiting && left !== null && !attempt.instruction ? `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}` : null,
                outcomeLabel: attempt.outcome ? this.outcomes[attempt.outcome] : null,
                overriddenLabel: attempt.overridden ? this.outcomes[attempt.overridden.from] : null,
                instructionLabel: attempt.instruction ? this.outcomes[attempt.instruction.outcome] : null,
                callCount: (attempt.calls ?? []).length,
                calls: (attempt.calls ?? []).map((call) => ({
                    ...call,
                    length: call.duration_s != null ? `${Math.floor(call.duration_s / 60)}:${String(call.duration_s % 60).padStart(2, '0')}` : null,
                })),
                choices: (attempt.allowed ?? []).map((key) => ({ key, label: this.outcomes[key] ?? key })),
                isAnswering: this.answering === attempt.id,
            };
        });
    }

    get needsDate() {
        return this.outcome === 'reschedule';
    }

    @task *load() {
        const id = this.args.resource?.id;
        if (!id) {
            return;
        }
        try {
            const response = yield this.fetch.get(`orders/${id}/delivery-attempts`, {}, { namespace: 'int/v1' });
            this.attempts = response?.attempts ?? [];
            this.outcomes = response?.outcomes ?? {};
        } catch (error) {
            this.attempts = [];
        }
    }

    @action reload() {
        this.load.perform();
    }

    @action startAnswer(attempt) {
        this.answering = attempt.id;
        this.outcome = attempt.waiting ? null : 'depot';
        this.message = '';
        this.date = null;
    }

    @action cancelAnswer() {
        this.answering = null;
    }

    @action chooseOutcome(key) {
        this.outcome = key;
    }

    @action setMessage(event) {
        this.message = event.target.value;
    }

    @action setDate(event) {
        this.date = event.target.value;
    }

    @task *send() {
        if (!this.outcome) {
            return;
        }
        try {
            const response = yield this.fetch.post(
                `orders/${this.args.resource.id}/delivery-attempts/instruct`,
                { attempt: this.answering, outcome: this.outcome, message: this.message || null, date: this.needsDate ? this.date : null },
                { namespace: 'int/v1' }
            );
            this.attempts = response?.attempts ?? this.attempts;
            this.answering = null;
            this.notifications.success(this.intl.t('order.delivery-attempts.sent'));
            if (typeof this.args.onChange === 'function') {
                this.args.onChange();
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
