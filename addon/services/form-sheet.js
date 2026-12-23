import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action, get, getProperties, set, setProperties } from '@ember/object';
import { isArray } from '@ember/array';
import { defer } from 'rsvp';

/**
 * The header's accept button: its label, icon, state and click all read from
 * the sheet's options, so `startLoading()` or `setOption('acceptButtonDisabled')`
 * shows at once.
 */
class AcceptButton {
    constructor(sheet) {
        this.sheet = sheet;
    }

    type = 'primary';
    size = 'xs';

    get text() {
        return this.sheet.option('acceptButtonText', 'Save');
    }

    get icon() {
        return this.sheet.option('acceptButtonIcon', 'check');
    }

    get permission() {
        return this.sheet.option('acceptButtonPermission');
    }

    get isLoading() {
        return Boolean(this.sheet.option('isLoading'));
    }

    get disabled() {
        return Boolean(this.sheet.option('acceptButtonDisabled')) || this.isLoading;
    }

    get onClick() {
        return this.sheet.accept;
    }
}

/**
 * A form modal shown as a sheet, with the modals manager's API on it: the
 * `confirm(modal, done)` and `decline(modal, done)` callbacks get this object
 * as `modal`, so `modal.startLoading()`, `modal.stopLoading()`, `modal.done()`,
 * `modal.getOption()`, `modal.getOptions()` and `modal.setOption()` work as
 * they do on a modal.
 */
export class FormSheet {
    @tracked settled = false;
    closing = false;

    constructor(options, { close }) {
        this.options = options;
        this.close = close;
        this.deferred = defer();
        this.acceptButton = new AcceptButton(this);
    }

    get promise() {
        return this.deferred.promise;
    }

    option(key, defaultValue = null) {
        const value = get(this.options, key);
        return value === undefined || value === null ? defaultValue : value;
    }

    @action getOption(key, defaultValue = null) {
        if (isArray(key)) {
            return this.getOptions(key);
        }
        const value = get(this.options, key);
        return value === undefined ? defaultValue : value;
    }

    @action getOptions(keys = []) {
        return keys?.length ? getProperties(this.options, keys) : this.options;
    }

    @action setOption(key, value) {
        set(this.options, key, value);
    }

    @action setOptions(values = {}) {
        setProperties(this.options, values);
    }

    @action invoke(fn, ...params) {
        const callable = get(this.options, fn);
        return typeof callable === 'function' ? callable(...params) : null;
    }

    @action startLoading() {
        this.setOption('isLoading', true);
    }

    @action stopLoading() {
        this.setOption('isLoading', false);
    }

    /** Accept, as a modal's confirm button: a promise closes the sheet once settled, `keepOpen` leaves it to `done()`. */
    @action accept() {
        if (this.settled || this.option('isLoading') || this.option('acceptButtonDisabled')) {
            return;
        }

        const confirm = this.options.confirm;
        const done = () => this.done('onConfirm');
        if (typeof confirm !== 'function') {
            return done();
        }

        const response = confirm(this, done);
        if (this.options.keepOpen === true) {
            return response;
        }
        if (response && typeof response.then === 'function') {
            return response.finally(done);
        }
        return response;
    }

    /** The sheet's × (or Escape): the modal's decline, then the sheet goes. */
    @action decline() {
        if (this.settled) {
            return;
        }

        // The sheet is already on its way out: a `modal.done()` from the decline must not close it again.
        this.closing = true;
        const decline = this.options.decline;
        if (typeof decline === 'function') {
            decline(this, () => this.done('onDecline'));
        }
        this.finish('onDecline');
    }

    /** Closes the sheet, as `modal.done()` closes a modal. */
    @action done(callbackName = 'onConfirm') {
        if (this.settled) {
            return Promise.resolve(true);
        }

        this.finish(callbackName);
        if (!this.closing) {
            this.closing = true;
            this.close();
        }
        return Promise.resolve(true);
    }

    finish(callbackName) {
        if (this.settled) {
            return;
        }

        this.settled = true;
        this.deferred.resolve(this);
        const callback = get(this.options, callbackName);
        if (typeof callback === 'function') {
            callback(this.options);
        }
        if (typeof this.options.onFinish === 'function') {
            this.options.onFinish(this.options);
        }
    }
}

/**
 * FormSheetService
 *
 * Shows a form modal (create / edit a record) as a sheet on the canvas, over
 * the page or stacked on the sheet that opened it; in the classic layout it is
 * the same modal as before. Call it as `modalsManager.show`:
 *
 * ```js
 * this.formSheet.show('modals/zone-form', { title, acceptButtonText, zone, confirm: (modal) => …, decline: (modal) => … });
 * ```
 *
 * The modal's template wraps its fields in `Modals::FormFrame` (passing
 * `@inSheet`), which is the modal frame in a modal and a padded body in a sheet.
 * The accept button sits in the sheet's header; × declines. Returns a promise
 * that resolves when the sheet (or modal) is done.
 *
 * @class FormSheetService
 */
export default class FormSheetService extends Service {
    @service modalsManager;
    @service resourceContextPanel;
    @service canvasShell;

    get isCanvas() {
        return this.canvasShell?.isCanvas === true;
    }

    @action show(component, options = {}) {
        if (!this.isCanvas || !this.resourceContextPanel) {
            return this.modalsManager.show(component, options);
        }

        let id = null;
        const sheet = new FormSheet(options, { close: () => id && this.resourceContextPanel.close(id) });

        id = this.resourceContextPanel.open({
            title: options.title,
            content: 'modals/form-sheet',
            formComponent: component,
            formOptions: options,
            formSheet: sheet,
            size: options.sheetSize ?? 'xs',
            actionButtons: [sheet.acceptButton],
            parkable: false,
            onClose: () => sheet.decline(),
        });

        return sheet.promise;
    }
}
