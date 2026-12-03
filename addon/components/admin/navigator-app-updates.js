import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const PLATFORM_FIELDS = ['minimum_version', 'latest_version', 'required_from', 'store_url', 'install_url'];

/**
 * Which Navigator app versions the instance still accepts, per platform, and the short
 * "what's new" lines a driver sees on the update screen. Organizations can override any
 * field for their own drivers from their Navigator App settings.
 */
export default class AdminNavigatorAppUpdatesComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked ios = this.emptyPlatform();
    @tracked android = this.emptyPlatform();
    @tracked notes = ['', '', ''];

    constructor() {
        super(...arguments);
        this.loadSettings.perform();
    }

    emptyPlatform() {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, '']));
    }

    fill(values = {}) {
        this.ios = { ...this.emptyPlatform(), ...this.clean(values.ios) };
        this.android = { ...this.emptyPlatform(), ...this.clean(values.android) };
        const notes = Array.isArray(values.release_notes) ? values.release_notes : [];
        this.notes = [0, 1, 2].map((index) => notes[index] ?? '');
    }

    clean(platform = {}) {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, platform?.[field] ?? '']));
    }

    @task *loadSettings() {
        try {
            const { navigatorAppVersion } = yield this.fetch.get('fleet-ops/settings/admin-navigator-app-version');
            this.fill(navigatorAppVersion);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action setField(platform, field, event) {
        this[platform] = { ...this[platform], [field]: event.target.value };
    }

    @action setNote(index, event) {
        const notes = [...this.notes];
        notes[index] = event.target.value;
        this.notes = notes;
    }

    @task *saveSettings() {
        try {
            const { navigatorAppVersion } = yield this.fetch.post('fleet-ops/settings/admin-navigator-app-version', {
                navigatorAppVersion: { ios: this.ios, android: this.android, release_notes: this.notes },
            });
            this.fill(navigatorAppVersion);
            this.notifications.success('Navigator app update settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
