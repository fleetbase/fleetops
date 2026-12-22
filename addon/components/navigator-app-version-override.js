import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const PLATFORM_FIELDS = ['minimum_version', 'latest_version', 'required_from', 'store_url', 'install_url'];

/** How each field is entered, with a realistic example per platform for its placeholder. */
const FIELD_META = {
    latest_version: { type: 'text', mono: true, examples: { ios: '3.0.1', android: '3.0.1' } },
    minimum_version: { type: 'text', mono: true, examples: { ios: '3.0.0', android: '3.0.0' } },
    required_from: { type: 'date', mono: false, examples: { ios: '2026-12-31', android: '2026-12-31' } },
    store_url: { type: 'url', mono: false, examples: { ios: 'https://apps.apple.com/app/id1234567890', android: 'https://play.google.com/store/apps/details?id=com.example.navigator' } },
    install_url: { type: 'url', mono: false, examples: { ios: 'https://testflight.apple.com/join/AbCd1234', android: 'https://example.com/navigator-3.0.1.apk' } },
};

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
    @tracked showAdvanced = false;

    constructor() {
        super(...arguments);
        this.load.perform();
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
        // Open Advanced when the organisation already set something there, so nothing set is hidden.
        if (['ios', 'android'].some((platform) => this[platform].minimum_version || this[platform].install_url)) {
            this.showAdvanced = true;
        }
    }

    get platforms() {
        return [
            { key: 'ios', title: 'iOS', values: this.ios, defaults: this.instance.ios },
            { key: 'android', title: 'Android', values: this.android, defaults: this.instance.android },
        ];
    }

    get noteRows() {
        return this.notes.map((value, index) => ({
            index,
            value,
            placeholder: this.instance.release_notes[index] || this.intl.t(`navigator-app-version-override.release-notes-example-${index + 1}`),
        }));
    }

    /** The instance's own release notes, shown as what drivers get while these are empty. */
    get instanceNotes() {
        return (this.instance.release_notes ?? []).filter(Boolean).join(' · ');
    }

    /** The fields most organisations use: a newer version, when it becomes required, and where to get it. */
    get basicFields() {
        return ['latest_version', 'required_from', 'store_url'].map((field) => this.fieldRow(field));
    }

    /** Rarely needed: blocking old versions at once, and an app handed out outside the stores. */
    get advancedFields() {
        return ['minimum_version', 'install_url'].map((field) => this.fieldRow(field));
    }

    /** One field with its label, help, and an input per platform (value, instance default, example). */
    fieldRow(field) {
        const key = field.replace(/_/g, '-');
        const meta = FIELD_META[field];
        return {
            field,
            id: `navigator-app-version-${key}`,
            label: this.intl.t(`navigator-app-version-override.${key}`),
            help: this.intl.t(`navigator-app-version-override.${key}-help`),
            type: meta.type,
            mono: meta.mono,
            platforms: this.platforms.map((platform) => ({
                key: platform.key,
                title: platform.title,
                value: platform.values[field],
                instanceDefault: platform.defaults[field],
                example: meta.examples[platform.key],
            })),
        };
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

    @action toggleAdvanced() {
        this.showAdvanced = !this.showAdvanced;
    }

    @action setNote(index, event) {
        const notes = [...this.notes];
        notes[index] = event.target.value;
        this.notes = notes;
    }

    @task *save({ quiet = false } = {}) {
        try {
            this.fill(
                yield this.fetch.post('fleet-ops/settings/navigator-app-version', {
                    navigatorAppVersion: { ios: this.ios, android: this.android, release_notes: this.notes },
                })
            );
            if (!quiet) {
                this.notifications.success(this.intl.t('navigator-app-version-override.saved'));
            }
        } catch (error) {
            this.notifications.serverError(error);
            throw error;
        }
    }
}
