import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const PLATFORM_FIELDS = ['minimum_version', 'latest_version', 'required_from', 'store_url', 'install_url'];

/**
 * The organization's own Navigator app versions: any field filled in here replaces the
 * instance's for its drivers; an empty field keeps the instance's, shown as the placeholder.
 */
export default class NavigatorAppVersionOverrideComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    @tracked ios = this.empty();
    @tracked android = this.empty();
    @tracked notes = ['', '', ''];
    @tracked instance = { ios: this.empty(), android: this.empty(), release_notes: [] };
    @tracked loaded = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    empty() {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, '']));
    }

    pick(platform = {}) {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, platform?.[field] ?? '']));
    }

    fill({ navigatorAppVersion = {}, instance = {} } = {}) {
        this.ios = this.pick(navigatorAppVersion.ios);
        this.android = this.pick(navigatorAppVersion.android);
        const notes = Array.isArray(navigatorAppVersion.release_notes) ? navigatorAppVersion.release_notes : [];
        this.notes = [0, 1, 2].map((index) => notes[index] ?? '');
        this.instance = { ios: this.pick(instance.ios), android: this.pick(instance.android), release_notes: Array.isArray(instance.release_notes) ? instance.release_notes : [] };
    }

    get platforms() {
        return [
            { key: 'ios', title: 'iOS', values: this.ios, defaults: this.instance.ios },
            { key: 'android', title: 'Android', values: this.android, defaults: this.instance.android },
        ];
    }

    get noteRows() {
        return this.notes.map((value, index) => ({ index, value, placeholder: this.instance.release_notes[index] ?? '' }));
    }

    @task *load() {
        try {
            this.fill(yield this.fetch.get('fleet-ops/settings/navigator-app-version'));
        } catch (error) {
            // Keep the empty form; saving will report any real problem.
        }
        this.loaded = true;
    }

    @action setField(platform, field, event) {
        this[platform] = { ...this[platform], [field]: event.target.value };
    }

    @action setNote(index, event) {
        const notes = [...this.notes];
        notes[index] = event.target.value;
        this.notes = notes;
    }

    @task *save() {
        try {
            this.fill(
                yield this.fetch.post('fleet-ops/settings/navigator-app-version', {
                    navigatorAppVersion: { ios: this.ios, android: this.android, release_notes: this.notes },
                })
            );
            this.notifications.success(this.intl.t('navigator-app-version-override.saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
