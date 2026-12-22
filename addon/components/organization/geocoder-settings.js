import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { geocoderFields, geocoderTestMessage } from '../../utils/geocoder-settings';

/**
 * Fleet-Ops Settings › Routing: the organization's own geocoder, when the
 * system administrator allows one. The providers it may choose and the fields
 * each one needs come from the server, so a provider an extension registers
 * shows here without a change to this component. Without its own, the
 * organization's addresses are looked up with the system geocoder.
 */
export default class OrganizationGeocoderSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service abilities;
    @tracked loaded = false;
    @tracked allowed = false;
    @tracked providers = [];
    /** The provider chosen in the form: empty for the system geocoder. */
    @tracked provider = '';
    /** The provider that is saved, if any. */
    @tracked savedProvider = null;
    @tracked providerSettings = {};
    @tracked secrets = {};
    @tracked source = 'system';
    @tracked activeProviderName = null;
    @tracked systemProviderName = null;
    @tracked testAddress = '';
    @tracked testResult = null;

    constructor() {
        super(...arguments);
        this.loadSettings.perform();
    }

    @task *loadSettings() {
        try {
            const settings = yield this.fetch.get('fleet-ops/settings/geocoder-settings');
            this.applySettings(settings);
            this.loaded = true;
        } catch {
            // Without the permission or the endpoint, there is no panel to show.
            this.loaded = false;
        }
    }

    @task *saveSettings() {
        if (!this.provider) {
            return yield this.useSystemGeocoder.perform();
        }

        try {
            const settings = yield this.fetch.post('fleet-ops/settings/geocoder-settings', this.settingsPayload);
            this.applySettings(settings);
            this.notifications.success('Geocoder settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Remove the organization's geocoder and its settings: it uses the system's again.
     */
    @task *useSystemGeocoder() {
        try {
            const settings = yield this.fetch.delete('fleet-ops/settings/geocoder-settings');
            this.applySettings(settings);
            this.testResult = null;
            this.notifications.success('This organization uses the system geocoder.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *testLookup() {
        this.testResult = null;

        try {
            this.testResult = yield this.fetch.post('fleet-ops/settings/geocoder-test', {
                provider: this.provider,
                settings: { ...(this.providerSettings[this.provider] ?? {}) },
                address: this.testAddress,
            });
        } catch (error) {
            this.testResult = { status: 'error', error: error?.message ?? 'The lookup could not be run.' };
        }
    }

    applySettings(settings = {}) {
        this.allowed = settings.allowed === true;
        this.providers = settings.providers ?? [];
        this.savedProvider = settings.provider ?? null;
        this.provider = this.providers.some((provider) => provider.key === this.savedProvider) ? this.savedProvider : '';
        this.secrets = { ...(settings.secrets ?? {}) };
        this.providerSettings = Object.fromEntries(Object.entries(settings.settings ?? {}).map(([key, values]) => [key, { ...values }]));
        this.source = settings.source ?? null;
        this.activeProviderName = settings.active_provider_name ?? null;
        this.systemProviderName = settings.system_provider_name ?? null;
    }

    /**
     * Only the chosen provider's settings are sent: the others keep what is saved.
     */
    get settingsPayload() {
        return {
            provider: this.provider,
            providers: { [this.provider]: { ...(this.providerSettings[this.provider] ?? {}) } },
        };
    }

    get canUpdate() {
        return this.abilities.can('fleet-ops update geocoder-settings');
    }

    /** Whether the organization may change its geocoder: the administrator allows it, and so does the user's role. */
    get editable() {
        return this.allowed && this.canUpdate;
    }

    get systemLabel() {
        return this.systemProviderName ? `System geocoder · ${this.systemProviderName}` : 'System geocoder';
    }

    /**
     * The system geocoder first, then the providers the administrator allows.
     * One whose package is not installed is listed, but cannot be chosen.
     */
    get providerOptions() {
        return [
            { key: '', label: this.systemLabel, disabled: false },
            ...this.providers.map((provider) => ({ key: provider.key, label: provider.available ? provider.name : `${provider.name} · not installed`, disabled: !provider.available })),
        ];
    }

    get selectedProvider() {
        return this.providers.find((provider) => provider.key === this.provider);
    }

    get fields() {
        return geocoderFields(this.selectedProvider, this.providerSettings[this.provider], this.secrets[this.provider], 'fleetops-organization-geocoder');
    }

    /** Which geocoder answers this organization's lookups now. */
    get inUse() {
        if (this.source === 'organization') {
            return `Your own · ${this.activeProviderName}`;
        }

        if (!this.activeProviderName) {
            return 'None is set up · addresses are not looked up';
        }

        return this.source === 'custom' ? this.activeProviderName : `System · ${this.activeProviderName}`;
    }

    get inUseSub() {
        // Saved settings the organization may not use, or that cannot work, leave it on the system geocoder
        return this.savedProvider && this.source !== 'organization' ? 'Your saved geocoder is not in use' : null;
    }

    get providerSub() {
        return this.selectedProvider?.description ?? 'Addresses are looked up with the geocoder your administrator set';
    }

    get testOk() {
        return this.testResult?.status === 'ok';
    }

    get testMessage() {
        return geocoderTestMessage(this.testResult);
    }

    @action selectProvider(event) {
        this.provider = event.target.value;
        this.testResult = null;
    }

    @action setProviderField(key, event) {
        this.writeProviderField(key, event.target.value);
    }

    /**
     * A saved secret is never sent to the console, so it is removed by name.
     */
    @action removeSecret(key) {
        this.writeProviderField(key, false);
        this.secrets = { ...this.secrets, [this.provider]: { ...(this.secrets[this.provider] ?? {}), [key]: false } };
    }

    writeProviderField(key, value) {
        this.providerSettings = { ...this.providerSettings, [this.provider]: { ...(this.providerSettings[this.provider] ?? {}), [key]: value } };
    }
}
