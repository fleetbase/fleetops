import Controller from '@ember/controller';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Settings › Vehicle papers. The kinds of paper save as they change (from their sheet); who is
 * told about them is saved from the settings bar, through the page's component.
 */
export default class SettingsVehiclePapersController extends Controller {
    papers = null;

    @action registerPapers(component, previous) {
        if (component) {
            this.papers = component;
        } else if (previous === this.papers) {
            this.papers = null;
        }
    }

    @task *saveSettings() {
        const saved = yield this.papers?.saveNotifyForPage();
        if (saved === false) {
            throw new Error('Vehicle papers notifications were not saved');
        }
    }

    @action discardSettings() {
        this.papers?.discardNotify();
    }
}
