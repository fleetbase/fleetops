import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, get } from '@ember/object';
import { isArray } from '@ember/array';
import { later } from '@ember/runloop';
import { task } from 'ember-concurrency';
import isObject from '@fleetbase/ember-core/utils/is-object';
import humanize from '@fleetbase/ember-core/utils/humanize';
import { fieldTypeIcon, groupColumns, fieldSpan, nextFieldSpan } from '@fleetbase/ember-ui/utils/custom-field-layout';
import contextComponentCallback from '@fleetbase/ember-core/utils/context-component-callback';

/**
 * Component class for managing custom fields within an order configuration.
 * This component allows for creating, editing, grouping, and managing custom fields,
 * along with their associated field groups in the context of an order configuration.
 *
 * @extends Component
 */
export default class OrderConfigManagerCustomFieldsComponent extends Component {
    @service store;
    @service notifications;
    @service modalsManager;
    @service customFieldsRegistry;
    @service intl;
    @service abilities;

    /**
     * Tracked array of field groups.
     * @tracked
     */
    @tracked groups = [];

    /**
     * Tracked property for the configuration being managed.
     * @tracked
     */
    @tracked config;

    /**
     * Tracked array of grid size options for the custom field groups.
     * @tracked
     */
    @tracked gridSizeOptions = [1, 2, 3];

    /**
     * Constructor for OrderConfigManagerCustomFieldsComponent.
     * Initializes the component with the provided configuration and loads custom fields.
     * @param {Object} owner - The owner of the component.
     * @param {Object} args - The arguments passed to the component, including the configuration.
     */
    constructor(owner, { config, configManagerContext }) {
        super(...arguments);
        this.config = config;
        this.loadCustomFields.perform();

        configManagerContext.on('onConfigChanged', (newConfig) => {
            this.changeConfig(newConfig);
        });
    }

    /**
     * Action method to select a grid size for a custom field group.
     * @param {Object} group - The custom field group to update.
     * @param {number} size - The selected grid size.
     * @action
     */
    @action selectGridSize(group, size) {
        // A new meta object, so the group's card sees the change at once.
        group.set('meta', { ...(isObject(group.meta) ? group.meta : {}), grid_size: size });

        return group.save().catch((error) => this.notifications.serverError(error));
    }

    /**
     * The groups, each with its column count and its fields as the card shows them: type icon and
     * label, what the field offers, and how many of the group's columns it spans.
     */
    get layout() {
        return (this.groups ?? []).map((group) => {
            const columns = groupColumns(group);
            const fields = get(group, 'customFields') ?? [];
            return {
                group,
                columns,
                fields: fields.map((field) => {
                    const span = fieldSpan(field, columns);
                    const options = isArray(field.options) ? field.options.length : 0;
                    return {
                        field,
                        span,
                        isFullRow: span >= columns,
                        icon: fieldTypeIcon(field.type),
                        typeLabel: humanize(field.type ?? ''),
                        meta: options ? this.intl.t('order-config-manager.custom-fields.option-count', { count: options }) : null,
                    };
                }),
            };
        });
    }

    /** The width chip: the field spans one more column, or back to one from a full row. */
    @task *cycleFieldSpan(item, columns, event) {
        event?.stopPropagation?.();
        const { field } = item;
        field.set('meta', { ...(isObject(field.meta) ? field.meta : {}), colSpan: nextFieldSpan(item.span, columns) });

        try {
            yield field.save();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Action method to create a new custom field within a group.
     * @param {Object} group - The group to add the new custom field to.
     * @action
     */
    @action createNewCustomField(group) {
        const customField = this.store.createRecord('custom-field', {
            label: 'Untitled Field',
            category_uuid: group.id,
            subject_uuid: this.config.id,
            subject_type: 'order-config',
            required: 0,
            options: [],
        });

        this.addCustomFieldToGroup(customField, group);
        this.editCustomField(customField);
    }

    /**
     * Action method to edit an existing custom field.
     * @param {Object} customField - The custom field to edit.
     * @action
     */
    @action editCustomField(customField) {
        contextComponentCallback(this, 'onContextChanged', customField);
        this.customFieldsRegistry.panel.edit(customField, {
            onFinish: () => {
                this.loadCustomFields.perform();
            },
        });
    }

    /**
     * Action method to delete a custom field.
     * @param {Object} customField - The custom field to delete.
     * @action
     */
    @action deleteCustomField(customField) {
        this.modalsManager.confirm({
            title: this.intl.t('order-config-manager.custom-fields.delete-custom-field-prompt.modal-title'),
            body: this.intl.t('order-config-manager.custom-fields.delete-custom-field-prompt.delete-body-message'),
            acceptButtonText: this.intl.t('order-config-manager.custom-fields.delete-custom-field-prompt.confirm-delete'),
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await customField.destroyRecord();
                    await this.loadCustomFields.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * Action method to create a new field group for custom fields.
     * @action
     */
    @action createNewFieldGroup() {
        const customFieldGroup = this.store.createRecord('category', {
            owner_uuid: this.config.id,
            owner_type: 'order-config',
            for: 'custom_field_group',
        });

        this.modalsManager.show('modals/custom-field-group-form', {
            title: this.intl.t('modals.new-custom-field-group.modal-title'),
            acceptButtonIcon: 'check',
            acceptButtonIconPrefix: 'fas',
            declineButtonIcon: 'times',
            declineButtonIconPrefix: 'fas',
            customFieldGroup,
            confirm: async (modal) => {
                if (!customFieldGroup.name) {
                    return;
                }

                modal.startLoading();

                try {
                    await customFieldGroup.save();
                    await this.loadCustomFields.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * Action method to delete a custom field group.
     * @param {Object} group - The field group to delete.
     * @action
     */
    @action deleteCustomFieldGroup(group) {
        this.modalsManager.confirm({
            title: this.intl.t('order-config-manager.custom-fields.delete-custom-field-group-prompt.modal-title'),
            body: this.intl.t('order-config-manager.custom-fields.delete-custom-field-group-prompt.delete-body-message'),
            acceptButtonText: this.intl.t('order-config-manager.custom-fields.delete-custom-field-group-prompt.confirm-delete'),
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await group.destroyRecord();
                    await this.loadCustomFields.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * A task method to load custom fields from the store and group them.
     * @task
     */
    @task *loadCustomFields() {
        this.groups = yield this.store.query('category', { owner_uuid: this.config.id, for: 'custom_field_group', sort: '-created_at' });
        this.customFields = yield this.store.query('custom-field', { subject_uuid: this.config.id, sort: '-created_at' });
        this.groupCustomFields();
        this.initializeContext();
    }

    /**
     * If any context is provided then initialize the state.
     *
     * @memberof OrderConfigManagerCustomFieldsComponent
     */
    initializeContext() {
        later(
            this,
            () => {
                const { context, contextModel } = this.args;
                if (typeof context === 'string' && contextModel === 'custom-field') {
                    const contextCustomField = this.store.peekRecord('custom-field', context);
                    if (contextCustomField) {
                        this.editCustomField(contextCustomField);
                    }
                }
            },
            300
        );
    }

    /**
     * Handle the change of config.
     *
     * @param {OrderConfigModel} newConfig
     * @memberof OrderConfigManagerCustomFieldsComponent
     */
    changeConfig(newConfig) {
        this.config = newConfig;
        this.loadCustomFields.perform();
    }

    /**
     * Adds a custom field to a specified group.
     * @param {Object} customField - The custom field to add.
     * @param {Object} group - The group to add the custom field to.
     */
    addCustomFieldToGroup(customField, group) {
        if (!isArray(group.customFields)) {
            group.customFields = [];
        }
        group.set('customFields', [...group.customFields, customField]);
    }

    /**
     * Organizes custom fields into their respective groups.
     */
    groupCustomFields() {
        for (let i = 0; i < this.groups.length; i++) {
            const group = this.groups[i];
            group.set(
                'customFields',
                this.customFields.filter((customField) => {
                    return customField.category_uuid === group.id;
                })
            );
        }
    }
}
