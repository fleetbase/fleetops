import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { scheduleOnce } from '@ember/runloop';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/**
 * Orchestrator::CardFieldsSettings
 *
 * Settings panel for configuring which fields appear on order cards in the
 * workbench. Fields are grouped by order config so the dispatcher can see
 * exactly which custom fields belong to which order type.
 *
 * Saves to company settings key: fleetops.orchestrator_card_fields
 * Shape: { standard: string[], byConfig: { [configUuid]: string[] }, meta: string[] }
 *
 * @arg onSaved - Optional action called after settings are saved
 * @arg embedded - Drawn inside a settings page section: one group of fields at
 *   a time (Standard, each order config, Meta) and no save button of its own
 * @arg onRegister - Called with the component (and with null when it goes), so
 *   a settings page can save and reload it with the rest of the page
 */
export default class OrchestratorCardFieldsSettingsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;

    /** Available order configs with their custom field definitions. */
    @tracked orderConfigs = [];

    /** Available meta keys discovered from recent orders. */
    @tracked availableMetaKeys = [];

    /** Current saved settings. */
    @tracked settings = {
        standard: ['pickup', 'dropoff', 'scheduled_at', 'customer', 'driver_assigned', 'vehicle_assigned', 'created_at'],
        byConfig: {},
        meta: [],
    };

    @tracked isLoaded = false;

    /** The group of fields shown when embedded: `standard`, `meta` or an order config's uuid. */
    @tracked group = 'standard';

    constructor() {
        super(...arguments);
        this.loadData.perform();
        // After this render: the page's section header has already read what
        // registering sets, so setting it now would change it mid-render.
        scheduleOnce('afterRender', this, this.register);
    }

    register() {
        if (!this.isDestroying && !this.isDestroyed) {
            this.args.onRegister?.(this);
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.args.onRegister?.(null);
    }

    /** The groups of fields to choose between when embedded. */
    get groupOptions() {
        return [
            { label: this.intl.t('orchestrator.standard-fields'), value: 'standard' },
            ...this.orderConfigs.map((config) => ({ label: config.name, value: config.uuid })),
            ...(this.availableMetaKeys.length ? [{ label: this.intl.t('orchestrator.meta-fields'), value: 'meta' }] : []),
        ];
    }

    /** The fields of the group shown, each `{ key, label, isSelected, toggle }`. */
    get groupFields() {
        if (this.group === 'standard') {
            return this.standardFieldOptions.map((field) => ({ ...field, isSelected: this.isStandardSelected(field.key), toggle: () => this.toggleStandardField(field.key) }));
        }

        if (this.group === 'meta') {
            return this.availableMetaKeys.map((key) => ({ key, label: key, isMono: true, isSelected: this.isMetaKeySelected(key), toggle: () => this.toggleMetaKey(key) }));
        }

        const config = this.orderConfigs.find((candidate) => candidate.uuid === this.group);
        return (config?.fields ?? []).map((field) => ({
            key: field.key,
            label: field.label,
            isSelected: this.isConfigFieldSelected(config.uuid, field.key),
            toggle: () => this.toggleConfigField(config.uuid, field.key),
        }));
    }

    /** How many fields are shown on cards, over every group. */
    get selectedCount() {
        const byConfig = Object.values(this.settings.byConfig ?? {}).reduce((total, keys) => total + (keys?.length ?? 0), 0);
        return (this.settings.standard?.length ?? 0) + (this.settings.meta?.length ?? 0) + byConfig;
    }

    @action selectGroup(group) {
        this.group = group;
    }

    get standardFieldOptions() {
        return [
            { key: 'tracking', label: this.intl.t('orchestrator.field-tracking') },
            { key: 'status', label: this.intl.t('orchestrator.field-status') },
            { key: 'scheduled_at', label: this.intl.t('orchestrator.field-scheduled-at') },
            { key: 'customer', label: this.intl.t('orchestrator.field-customer') },
            { key: 'type', label: this.intl.t('orchestrator.field-type') },
            { key: 'notes', label: this.intl.t('orchestrator.field-notes') },
            { key: 'priority', label: this.intl.t('orchestrator.field-priority') },
            { key: 'dropoff', label: this.intl.t('orchestrator.dropoff') },
            { key: 'pickup', label: this.intl.t('orchestrator.pickup') },
            { key: 'driver_assigned', label: this.intl.t('orchestrator.driver-assigned') },
            { key: 'vehicle_assigned', label: this.intl.t('orchestrator.vehicle-assigned') },
            { key: 'created_at', label: this.intl.t('orchestrator.created') },
        ];
    }

    @task *loadData() {
        try {
            const [configsResult, settingsResult] = yield Promise.all([
                this.fetch.get('fleet-ops/orchestrator/order-config-fields'),
                this.fetch.get('fleet-ops/settings/orchestrator-card-fields').catch(() => null),
            ]);

            // Backend returns { configs: [...], meta_keys: [...] }
            this.orderConfigs = configsResult?.configs ?? [];
            this.availableMetaKeys = configsResult?.meta_keys ?? [];

            if (settingsResult?.settings) {
                this.settings = {
                    standard: settingsResult.settings.standard ?? this.settings.standard,
                    byConfig: settingsResult.settings.byConfig ?? {},
                    meta: settingsResult.settings.meta ?? [],
                };
            }
        } catch (error) {
            this.notifications.serverError(error);
        } finally {
            this.isLoaded = true;
        }
    }

    @task *saveSettings({ quiet = false } = {}) {
        try {
            yield this.fetch.post('fleet-ops/settings/orchestrator-card-fields', {
                settings: this.settings,
            });
            if (!quiet) {
                this.notifications.success(this.intl.t('orchestrator.card-fields-saved'));
            }
            this.args.onSaved?.();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action toggleStandardField(key) {
        const current = this.settings.standard ?? [];
        const updated = current.includes(key) ? current.filter((k) => k !== key) : [...current, key];
        this.settings = { ...this.settings, standard: updated };
    }

    // configUuid here is the real UUID (not public_id) so it matches order.order_config_uuid
    @action toggleConfigField(configUuid, fieldKey) {
        const byConfig = { ...(this.settings.byConfig ?? {}) };
        const current = byConfig[configUuid] ?? [];
        byConfig[configUuid] = current.includes(fieldKey) ? current.filter((k) => k !== fieldKey) : [...current, fieldKey];
        this.settings = { ...this.settings, byConfig };
    }

    @action toggleMetaKey(key) {
        const current = this.settings.meta ?? [];
        const updated = current.includes(key) ? current.filter((k) => k !== key) : [...current, key];
        this.settings = { ...this.settings, meta: updated };
    }

    /**
     * These three methods are called with arguments from HBS so they must be
     * decorated with @action to satisfy Glimmer's template invocation rules.
     */
    @action isStandardSelected(key) {
        return (this.settings.standard ?? []).includes(key);
    }

    // configUuid here is the real UUID (not public_id) so it matches order.order_config_uuid
    @action isConfigFieldSelected(configUuid, fieldKey) {
        return (this.settings.byConfig?.[configUuid] ?? []).includes(fieldKey);
    }

    @action isMetaKeySelected(key) {
        return (this.settings.meta ?? []).includes(key);
    }
}
