import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * The depot's cash desk (Operations › Cash).
 *
 * The person at the desk reads their four-digit code to a driver handing cash
 * in; the driver types it on their phone and the hand-over is confirmed. They
 * can enter what they counted for a driver first: a count that differs from
 * what the app says goes back to the driver's phone to send with a note or to
 * count again. Hand-overs a driver left for the console are confirmed here,
 * with what was counted. A difference is recorded, never settled here.
 */
export default class CashHandoverDeskComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked code = null;
    @tracked holding = [];
    @tracked waiting = [];
    @tracked recent = [];
    @tracked counts = {};
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task *load() {
        try {
            const desk = yield this.fetch.get('fleet-ops/cash-handovers/desk');
            this.code = desk.code;
            this.holding = desk.holding ?? [];
            this.waiting = desk.waiting ?? [];
            this.recent = desk.recent ?? [];
            const counts = {};
            for (const driver of this.holding) counts[driver.id] = driver.count?.amount ?? null;
            for (const handover of this.waiting) counts[handover.id] = handover.amount_expected;
            this.counts = counts;
        } catch (error) {
            this.notifications.serverError(error);
        }
        this.loaded = true;
    }

    get codeDigits() {
        return String(this.code?.code ?? '').split('');
    }

    @action setCount(key, amount) {
        this.counts = { ...this.counts, [key]: amount };
    }

    @task *rotateCode() {
        try {
            const { code } = yield this.fetch.post('fleet-ops/cash-handovers/desk/code');
            this.code = code;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *recordCount(driver) {
        try {
            const amount = this.counts[driver.id];
            yield this.fetch.post('fleet-ops/cash-handovers/desk/count', { driver: driver.id, amount: amount ?? null });
            this.notifications.success(this.intl.t('cash-handover-desk.count-recorded', { name: driver.name }));
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *confirm(handover) {
        try {
            yield this.fetch.post(`fleet-ops/cash-handovers/${handover.id}/confirm`, { amount_counted: this.counts[handover.id] ?? handover.amount_expected });
            this.notifications.success(this.intl.t('cash-handover-desk.confirmed', { name: handover.driver?.name ?? '' }));
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *dispute(handover) {
        try {
            yield this.fetch.post(`fleet-ops/cash-handovers/${handover.id}/dispute`);
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
