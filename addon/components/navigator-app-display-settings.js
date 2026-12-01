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

    @tracked settings = { showServiceRateToDrivers: true, allowDriverDispatch: false, allowDriverCloseIssues: false, allowDriverReopenIssues: true, autoSendTrackingLink: false, driverShifts: true, driverBreaks: true, hoursOfServiceRules: 'eu', failedDeliveryDispatchDecides: false, failedDeliveryDecideMinutes: 5, failedDeliveryCallFirst: false, failedDeliveryAllowNeighbour: true, failedDeliveryAllowSafePlace: true, allowDriverOptimise: true, allowDriverReorder: true, driverRouteChangesNeedApproval: false, allowDriverAddStops: true, allowDriverAddOrderWaypoints: false };
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @task *load() {
        try {
            const { navigatorAppSettings } = yield this.fetch.get('fleet-ops/settings/navigator-app-settings');
            this.settings = { ...this.settings, ...(navigatorAppSettings ?? {}) };
        } catch (error) {
            // Keep the defaults on screen; saving will report any real problem.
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

    @task *save() {
        try {
            const { navigatorAppSettings } = yield this.fetch.post('fleet-ops/settings/navigator-app-settings', { navigatorAppSettings: this.settings });
            this.settings = { ...this.settings, ...(navigatorAppSettings ?? {}) };
            this.notifications.success(this.intl.t('navigator-app-display-settings.saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
