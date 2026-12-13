import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Settings › Navigator app. Each section loads and saves its own settings; they register here
 * so the settings bar saves and discards the whole page at once (saveForPage and reload).
 */
export default class SettingsNavigatorAppController extends Controller {
    @service notifications;
    @service intl;

    sections = new Set();

    @action registerSection(component, previous) {
        if (component) {
            this.sections.add(component);
        } else if (previous) {
            this.sections.delete(previous);
        }
    }

    @task *saveSettings() {
        const results = yield Promise.allSettled([...this.sections].map((section) => section.saveForPage()));
        if (results.every((result) => result.status === 'fulfilled')) {
            this.notifications.success(this.intl.t('navigator-app-display-settings.saved'));
        }
    }

    @action discardSettings() {
        return Promise.all([...this.sections].map((section) => section.reload()));
    }
}
