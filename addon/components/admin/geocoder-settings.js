import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * System admin › Platform › Maps and routing: which geocoder turns addresses
 * into map points, and its settings. The providers and the fields each one
 * needs come from the server, so a provider an extension registers shows here
 * without a change to this component.
 */
export default class AdminGeocoderSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked providers = [{ key: 'google', name: 'Google Maps', available: true, schema: [] }];
    @tracked provider = 'google';
    @tracked providerSettings = {};
    @tracked secrets = {};
    @tracked timeout = 2;
    @tracked googleFallback = true;
    @tracked googleConfigured = false;
    @tracked testAddress = '';
    @tracked testResult = null;

    constructor() {
        super(...arguments);
        this.loadSettings.perform();
    }

    @task *loadSettings() {
        try {
            const settings = yield this.fetch.get('fleet-ops/settings/admin-geocoder-settings');
            this.applySettings(settings);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *saveSettings() {
        try {
            const settings = yield this.fetch.post('fleet-ops/settings/admin-geocoder-settings', this.settingsPayload);
            this.applySettings(settings);
            this.notifications.success('Geocoder settings saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *testLookup() {
        this.testResult = null;

        try {
            this.testResult = yield this.fetch.post('fleet-ops/settings/admin-geocoder-test', {
                provider: this.provider,
                settings: { ...(this.providerSettings[this.provider] ?? {}) },
                timeout: this.timeoutSeconds,
                address: this.testAddress,
            });
        } catch (error) {
            this.testResult = { status: 'error', error: error?.message ?? 'The lookup could not be run.' };
        }
    }

    applySettings(settings = {}) {
        this.providers = settings.providers ?? this.providers;
        this.provider = settings.provider ?? this.provider;
        this.timeout = settings.timeout ?? this.timeout;
        this.googleFallback = settings.google_fallback ?? this.googleFallback;
        this.googleConfigured = settings.google_configured === true;
        this.secrets = { ...(settings.secrets ?? {}) };
        this.providerSettings = Object.fromEntries(Object.entries(settings.settings ?? {}).map(([key, values]) => [key, { ...values }]));
    }

    get timeoutSeconds() {
        return Number(this.timeout) || 2;
    }

    get settingsPayload() {
        return {
            provider: this.provider,
            timeout: this.timeoutSeconds,
            google_fallback: this.googleFallback,
            providers: Object.fromEntries(Object.entries(this.providerSettings).map(([key, values]) => [key, { ...values }])),
        };
    }

    /**
     * A provider whose package is not installed is listed, but cannot be chosen.
     */
    get providerOptions() {
        return this.providers.map((provider) => ({
            key: provider.key,
            label: provider.available ? provider.name : `${provider.name} · install ${provider.package ?? 'its package'}`,
            disabled: !provider.available,
        }));
    }

    get selectedProvider() {
        return this.providers.find((provider) => provider.key === this.provider);
    }

    get isGoogle() {
        return this.provider === 'google';
    }

    get providerSub() {
        return this.selectedProvider?.description ?? 'Turns addresses into map points and points into addresses';
    }

    /**
     * The selected provider's fields, as its settings schema describes them.
     */
    get fields() {
        const values = this.providerSettings[this.provider] ?? {};
        const secrets = this.secrets[this.provider] ?? {};

        return (this.selectedProvider?.schema ?? []).map((field) => {
            const isSecret = field.type === 'secret';
            const secretSet = isSecret && secrets[field.key] === true;

            return {
                ...field,
                id: `fleetops-admin-geocoder-${this.provider}-${field.key}`,
                label: field.required ? field.label : `${field.label} (optional)`,
                value: values[field.key] || '',
                isSelect: field.type === 'select',
                inputType: isSecret ? 'password' : field.type === 'url' ? 'url' : 'text',
                placeholder: secretSet ? 'Saved · leave empty to keep it' : (field.default ?? ''),
                secretSet,
            };
        });
    }

    get fallbackSub() {
        return this.googleConfigured ? 'Google is asked when this provider fails or finds nothing' : 'Needs a Google Maps API key under Services · not used until one is set';
    }

    get testOk() {
        return this.testResult?.status === 'ok';
    }

    get testMessage() {
        if (!this.testResult) {
            return '';
        }

        if (!this.testOk) {
            return this.testResult.error ?? 'The lookup failed.';
        }

        const { address, latitude, longitude } = this.testResult.result ?? {};
        const point = latitude === null || latitude === undefined ? 'no coordinates' : `${latitude}, ${longitude}`;

        return `${address || 'Found'} · ${point}`;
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

    @action setField(property, event) {
        this[property] = event.target.value;
    }
}
