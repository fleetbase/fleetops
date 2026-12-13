import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * What the organization shows its drivers in the Navigator app.
 */
export default class NavigatorAppDisplaySettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service store;
    @service currentUser;

    @tracked settings = {
        showServiceRateToDrivers: true,
        allowDriverDispatch: false,
        allowDriverCloseIssues: false,
        allowDriverReopenIssues: true,
        autoSendTrackingLink: false,
        driverShifts: true,
        driverBreaks: true,
        hoursOfServiceRules: 'eu',
        failedDeliveryDispatchDecides: false,
        failedDeliveryDecideMinutes: 5,
        failedDeliveryCallFirst: false,
        failedDeliveryAllowNeighbour: true,
        failedDeliveryAllowSafePlace: true,
        allowDriverOptimise: true,
        allowDriverReorder: true,
        driverRouteChangesNeedApproval: false,
        allowDriverAddStops: true,
        allowDriverAddOrderWaypoints: false,
        driverOrderWaypointsNeedApproval: true,
        allowDriverCreateOrders: false,
        driverCreateOrderTypes: [],
        driverCreateOrderPickupFrom: 'driver',
        driverCreateOrderAllowCod: true,
        driverCreateOrderCodLimit: 50000,
        driverCreateOrderSendTrackingLink: true,
        driverCreatedOrdersNeedReview: false,
    };
    @tracked orderConfigs = [];
    @tracked currency = 'USD';
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
        this.loadOrderConfigs.perform();
        this.args.onRegister?.(this);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.args.onRegister?.(null, this);
    }

    /** The page's Save and Discard. */
    saveForPage() {
        return this.save.perform({ quiet: true });
    }

    reload() {
        return this.load.perform();
    }

    /** The organisation's order types, for the ones drivers may create orders with. */
    @task *loadOrderConfigs() {
        try {
            this.orderConfigs = yield this.store.findAll('order-config').then(Array.from);
        } catch (error) {
            this.orderConfigs = [];
        }
    }

    get orderTypeChips() {
        const chosen = this.settings.driverCreateOrderTypes ?? [];
        return this.orderConfigs.map((config) => ({ id: config.public_id, name: config.name, on: chosen.includes(config.public_id) }));
    }

    /** What each option does in the app, off and on (s228). */
    get whatTheAppDoes() {
        return ['add-waypoints', 'at-once', 'create-orders', 'order-types', 'cod', 'offline'].map((key) => ({
            option: this.intl.t(`navigator-app-display-settings.does-${key}`),
            off: this.intl.t(`navigator-app-display-settings.does-${key}-off`),
            on: this.intl.t(`navigator-app-display-settings.does-${key}-on`),
        }));
    }

    @task *load() {
        try {
            const { navigatorAppSettings } = yield this.fetch.get('fleet-ops/settings/navigator-app-settings');
            this.settings = { ...this.settings, ...(navigatorAppSettings ?? {}) };
        } catch (error) {
            // Keep the defaults on screen; saving will report any real problem.
        }
        // The cash limit is in the organisation's own currency, as the server reads it
        // (NavigatorSettings::currency: the company's currency, USD when it never chose one).
        try {
            const company = yield this.currentUser.loadCompany();
            this.currency = company?.currency ? String(company.currency).toUpperCase() : 'USD';
        } catch (error) {
            this.currency = 'USD';
        }
        this.loaded = true;
    }

    @action toggleServiceRate(showServiceRateToDrivers) {
        this.settings = { ...this.settings, showServiceRateToDrivers };
    }

    @action toggleDriverDispatch(allowDriverDispatch) {
        this.settings = { ...this.settings, allowDriverDispatch };
    }

    @action toggleDriverCloseIssues(allowDriverCloseIssues) {
        this.settings = { ...this.settings, allowDriverCloseIssues };
    }

    @action toggleDriverReopenIssues(allowDriverReopenIssues) {
        this.settings = { ...this.settings, allowDriverReopenIssues };
    }

    @action toggleAutoSendTrackingLink(autoSendTrackingLink) {
        this.settings = { ...this.settings, autoSendTrackingLink };
    }

    @action toggleDriverShifts(driverShifts) {
        this.settings = { ...this.settings, driverShifts };
    }

    @action toggleDriverBreaks(driverBreaks) {
        this.settings = { ...this.settings, driverBreaks };
    }

    /** The drivers' hours rules the app counts against: GB/EU, US FMCSA, or none. */
    get hoursRuleOptions() {
        return ['eu', 'us_fmcsa', 'off'].map((value) => ({ value, label: this.intl.t(`navigator-app-display-settings.hours-rules-${value}`) }));
    }

    @action setHoursRules(event) {
        this.settings = { ...this.settings, hoursOfServiceRules: event.target.value };
    }

    @action toggleFailedDeliveryDispatchDecides(failedDeliveryDispatchDecides) {
        this.settings = { ...this.settings, failedDeliveryDispatchDecides };
    }

    @action setFailedDeliveryDecideMinutes(event) {
        this.settings = { ...this.settings, failedDeliveryDecideMinutes: parseInt(event.target.value, 10) || 5 };
    }

    @action toggleFailedDeliveryCallFirst(failedDeliveryCallFirst) {
        this.settings = { ...this.settings, failedDeliveryCallFirst };
    }

    @action toggleFailedDeliveryAllowNeighbour(failedDeliveryAllowNeighbour) {
        this.settings = { ...this.settings, failedDeliveryAllowNeighbour };
    }

    @action toggleFailedDeliveryAllowSafePlace(failedDeliveryAllowSafePlace) {
        this.settings = { ...this.settings, failedDeliveryAllowSafePlace };
    }

    @action toggleDriverOptimise(allowDriverOptimise) {
        this.settings = { ...this.settings, allowDriverOptimise };
    }

    @action toggleDriverReorder(allowDriverReorder) {
        this.settings = { ...this.settings, allowDriverReorder };
    }

    @action toggleDriverRouteChangesNeedApproval(driverRouteChangesNeedApproval) {
        this.settings = { ...this.settings, driverRouteChangesNeedApproval };
    }

    @action toggleDriverAddStops(allowDriverAddStops) {
        this.settings = { ...this.settings, allowDriverAddStops };
    }

    @action toggleDriverAddOrderWaypoints(allowDriverAddOrderWaypoints) {
        this.settings = { ...this.settings, allowDriverAddOrderWaypoints };
    }

    @action setOrderWaypointsNeedApproval(driverOrderWaypointsNeedApproval) {
        this.settings = { ...this.settings, driverOrderWaypointsNeedApproval };
    }

    @action toggleDriverCreateOrders(allowDriverCreateOrders) {
        this.settings = { ...this.settings, allowDriverCreateOrders };
    }

    /** Ticked in the order they were ticked: the first is the app's default. */
    @action toggleOrderType(id) {
        const chosen = this.settings.driverCreateOrderTypes ?? [];
        const driverCreateOrderTypes = chosen.includes(id) ? chosen.filter((x) => x !== id) : [...chosen, id];
        this.settings = { ...this.settings, driverCreateOrderTypes };
    }

    @action setPickupFrom(driverCreateOrderPickupFrom) {
        this.settings = { ...this.settings, driverCreateOrderPickupFrom };
    }

    @action toggleAllowCod(event) {
        this.settings = { ...this.settings, driverCreateOrderAllowCod: event.target.checked };
    }

    /**
     * MoneyInput reports the amount in the currency's minor unit (cents, pence; the main unit
     * for a currency without decimals), which is what the server stores. 0 means no limit.
     */
    @action setCodLimit(driverCreateOrderCodLimit) {
        this.settings = { ...this.settings, driverCreateOrderCodLimit: Math.max(0, Math.round(Number(driverCreateOrderCodLimit)) || 0) };
    }

    @action toggleSendTrackingLink(event) {
        this.settings = { ...this.settings, driverCreateOrderSendTrackingLink: event.target.checked };
    }

    @action toggleNeedsReview(event) {
        this.settings = { ...this.settings, driverCreatedOrdersNeedReview: event.target.checked };
    }

    @task *save({ quiet = false } = {}) {
        try {
            const { navigatorAppSettings } = yield this.fetch.post('fleet-ops/settings/navigator-app-settings', { navigatorAppSettings: this.settings });
            this.settings = { ...this.settings, ...(navigatorAppSettings ?? {}) };
            if (!quiet) {
                this.notifications.success(this.intl.t('navigator-app-display-settings.saved'));
            }
        } catch (error) {
            this.notifications.serverError(error);
            throw error;
        }
    }
}
