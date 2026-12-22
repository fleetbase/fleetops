import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Component class for managing the details of an order configuration.
 * This component allows for saving and deleting order configurations,
 * with user feedback through notifications and confirmation modals.
 *
 * @extends Component
 */
export default class OrderConfigManagerDetailsComponent extends Component {
    @service modalsManager;
    @service notifications;
    @service intl;
    @service store;

    /**
     * Tracked property for the configuration being managed.
     * @tracked
     */
    @tracked config;

    /**
     * Constructor for OrderConfigManagerDetailsComponent.
     * Initializes the component with the provided configuration.
     * @param {Object} owner - The owner of the component.
     * @param {Object} args - The arguments passed to the component, including the configuration.
     */
    constructor(owner, { config, configManagerContext }) {
        super(...arguments);
        this.config = config;

        configManagerContext.on('onConfigChanged', (newConfig) => {
            this.changeConfig(newConfig);
        });
    }

    /** The fields edited here that aren't saved yet. */
    get changedFields() {
        const config = this.args.config;
        if (!config?.hasDirtyAttributes || config.isNew) {
            return [];
        }

        const changed = Object.keys(config.changedAttributes?.() ?? {});
        return ['name', 'description', 'tags'].filter((field) => changed.includes(field));
    }

    get unsavedCount() {
        return this.changedFields.length;
    }

    /** The changed fields by name, for the unsaved bar. */
    get changedLabels() {
        return this.changedFields.map((field) => this.intl.t(`order-config-manager.details.${field}`)).join(', ');
    }

    @action addTag(tag) {
        this.args.config.tags = [...(this.args.config.tags ?? []), tag];
    }

    @action removeTag(index) {
        this.args.config.tags = (this.args.config.tags ?? []).filter((_, position) => position !== index);
    }

    /** Puts back the saved name, description and tags. */
    @action discard() {
        const config = this.args.config;
        const changed = config.changedAttributes?.() ?? {};
        this.changedFields.forEach((field) => {
            config[field] = changed[field][0];
        });
    }

    /**
     * Task method to save the current configuration.
     * Provides user feedback and executes callback on successful update.
     * @action
     */
    @task *save() {
        try {
            yield this.config.save();
            this.notifications.success(this.intl.t('order-config-manager.saved-success-message', { orderConfigName: this.config.name }));
            if (typeof this.args.onConfigUpdated === 'function') {
                this.args.onConfigUpdated(this.config);
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Action method to delete the current configuration.
     * Provides a confirmation modal and executes callback on successful deletion.
     * @action
     */
    @action delete() {
        this.modalsManager.confirm({
            title: this.intl.t('order-config-manager.details.delete.delete-title'),
            body: this.intl.t('order-config-manager.details.delete.delete-body-message'),
            acceptButtonText: this.intl.t('order-config-manager.details.delete.confirm-delete'),
            confirm: async (modal) => {
                if (typeof this.args.onConfigDeleting === 'function') {
                    this.args.onConfigDeleting(this.config);
                }

                modal.startLoading();

                try {
                    await this.deleteConfig.perform();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    /**
     * Task to delete current order config.
     *
     * @memberof OrderConfigManagerDetailsComponent
     */
    @task *deleteConfig() {
        try {
            yield this.config.destroyRecord();
            this.notifications.success(`Order config ${this.config.name} was deleted.`);

            if (typeof this.args.onConfigDeleted === 'function') {
                this.args.onConfigDeleted();
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /**
     * Handle change of config.
     *
     * @param {OrderConfigModel} newConfig
     * @memberof OrderConfigManagerDetailsComponent
     */
    changeConfig(newConfig) {
        this.config = newConfig;
    }
}
