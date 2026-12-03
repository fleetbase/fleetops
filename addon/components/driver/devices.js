import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import formatWhen from '../../utils/driver-panel-date';

const PLATFORM_OS = { ios: 'iOS', android: 'Android' };

/**
 * The phones a driver uses the Navigator app on, one line each: what it is, when it was
 * last seen, the app version, whether the driver is signed in on it, and Notify.
 * Notifying one phone or all of them opens Modals::DriverNotify.
 */
export default class DriverDevicesComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;

    @tracked devices = [];
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get driverId() {
        return this.args.resource?.id;
    }

    get firstName() {
        const name = (this.args.resource?.name ?? '').trim();
        return name ? name.split(/\s+/)[0] : null;
    }

    get notifyAllText() {
        return this.firstName ? this.intl.t('driver-devices.notify-name', { name: this.firstName }) : this.intl.t('driver-devices.notify-all');
    }

    get rows() {
        return this.devices.map((device) => {
            const what = [device.manufacturer, device.model].filter(Boolean).join(' ');
            const status = device.status === 'invalid' ? 'invalid' : device.signed_in ? 'signed-in' : 'signed-out';
            const line = [what, this.osOf(device), device.last_seen_at ? this.intl.t('driver-devices.last-seen', { date: formatWhen(device.last_seen_at, this.intl) }) : null]
                .filter(Boolean)
                .join(' · ');
            return {
                ...device,
                heading: device.name || what || (device.platform === 'ios' ? 'iPhone' : device.platform === 'android' ? 'Android phone' : this.intl.t('driver-devices.unknown-device')),
                line,
                version: device.app_version ? (device.app_build ? `${device.app_version} (${device.app_build})` : device.app_version) : null,
                status,
                statusLabel: this.intl.t(`driver-devices.status-${status}`),
                statusHelp: status === 'invalid' ? this.intl.t('driver-devices.status-invalid-help') : null,
                isDevelopment: ['development', 'sandbox', 'debug'].includes(device.environment),
            };
        });
    }

    get summaryLine() {
        const rows = this.rows;
        const parts = [];
        const signedIn = rows.filter((row) => row.status === 'signed-in').length;
        const signedOut = rows.filter((row) => row.status === 'signed-out').length;
        const invalid = rows.filter((row) => row.status === 'invalid').length;
        if (signedIn) {
            parts.push(this.intl.t('driver-devices.summary-signed-in', { count: signedIn }));
        }
        if (signedOut) {
            parts.push(this.intl.t('driver-devices.summary-signed-out', { count: signedOut }));
        }
        if (invalid) {
            parts.push(this.intl.t('driver-devices.summary-invalid', { count: invalid }));
        }
        return parts.join(' · ');
    }

    get canPushAny() {
        return this.devices.some((device) => device.can_push);
    }

    /** "iOS 26.5"; the server may send the version alone. */
    osOf(device) {
        const version = device.os_version;
        if (!version) {
            return PLATFORM_OS[device.platform] ?? null;
        }
        return /^\d/.test(String(version)) && PLATFORM_OS[device.platform] ? `${PLATFORM_OS[device.platform]} ${version}` : version;
    }

    @task *load() {
        if (!this.driverId) {
            return;
        }
        try {
            const { devices } = yield this.fetch.get(`drivers/${this.driverId}/devices`, {});
            this.devices = devices ?? [];
        } catch (error) {
            this.devices = [];
        }
        this.loaded = true;
    }

    /** Send to one phone (`target` is its id) or every phone (`null`); true once it went. */
    @task *send(target, title, message) {
        try {
            const result = yield this.fetch.post(`drivers/${this.driverId}/send-notification`, { title, message, device: target });
            this.devices = result.devices ?? this.devices;
            if (result.failures?.length) {
                this.notifications.warning(this.intl.t('driver-devices.sent-partly', { reason: result.failures.join(', ') }));
            } else {
                this.notifications.success(this.intl.t('driver-devices.sent', { count: result.sent_to }));
            }
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            this.load.perform();
            return false;
        }
    }

    /** The notify window, for one phone or (with no device) every phone the driver is signed in on. */
    @action compose(device) {
        const target = device?.id ?? null;
        const reachable = this.devices.filter((candidate) => candidate.can_push).length;
        const name = this.firstName;
        let helpText;
        if (device) {
            helpText = this.intl.t('driver-devices.to-one-device', { device: device.heading ?? device.name ?? '' });
        } else {
            helpText = name ? this.intl.t('driver-devices.to-all-devices-name', { count: reachable, name }) : this.intl.t('driver-devices.to-all-devices');
        }
        this.modalsManager.show('modals/driver-notify', {
            modalClass: 'modal-sm',
            heading: device ? this.intl.t('driver-devices.notify-one') : this.notifyAllText,
            helpText,
            send: (title, message) => this.send.perform(target, title, message),
        });
    }
}
