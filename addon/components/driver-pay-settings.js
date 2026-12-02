import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Whether drivers see their pay in the Navigator app (Me › Earnings), what a
 * job pays, and the day pay is paid out. Off by default: salaried drivers see
 * no pay at all. Bank details are never asked for in the app.
 */
export default class DriverPaySettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service currentUser;

    @tracked settings = { showPayToDrivers: false, currency: null, basePerJob: 0, perExtraWaypoint: 0, attemptPay: 0, payoutWeekday: 1 };
    @tracked loaded = false;
    /** The organisation's own currency (USD when it never chose one): what pay falls back to. */
    @tracked companyCurrency = 'USD';

    /**
     * The currency every amount on this panel is in. Never empty: the setting is null until
     * someone picks one, and an empty currency left the money inputs with no symbol at all.
     */
    get currency() {
        const chosen = this.settings.currency ? String(this.settings.currency).trim().toUpperCase() : '';
        return chosen || this.companyCurrency;
    }

    get weekdays() {
        return [1, 2, 3, 4, 5, 6, 7].map((value) => ({ value, label: this.intl.t(`driver-pay-settings.weekday-${value}`) }));
    }

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task *load() {
        try {
            const { driverPaySettings } = yield this.fetch.get('fleet-ops/settings/driver-pay-settings');
            this.settings = { ...this.settings, ...(driverPaySettings ?? {}) };
        } catch (error) {
            // Keep the defaults on screen; saving reports any real problem.
        }
        try {
            const company = yield this.currentUser.loadCompany();
            this.companyCurrency = company?.currency ? String(company.currency).toUpperCase() : 'USD';
        } catch (error) {
            this.companyCurrency = 'USD';
        }
        this.loaded = true;
    }

    @action set(key, value) {
        this.settings = { ...this.settings, [key]: value };
    }

    @action setWeekday(event) {
        this.set('payoutWeekday', Number(event?.target?.value ?? event));
    }

    @task *save() {
        try {
            const { driverPaySettings } = yield this.fetch.post('fleet-ops/settings/driver-pay-settings', { driverPaySettings: this.settings });
            this.settings = { ...this.settings, ...(driverPaySettings ?? {}) };
            this.notifications.success(this.intl.t('driver-pay-settings.saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
