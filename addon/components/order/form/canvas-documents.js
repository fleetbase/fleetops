import OrderFormDocumentsComponent from './documents';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/**
 * F1 · What travels with the order: the driver's notes, files and metadata, a line each.
 * Of an order being edited: `@was`, its changes by their key, and `@notesLock`, why its notes stay.
 */
export default class OrderFormCanvasDocumentsComponent extends OrderFormDocumentsComponent {
    @service modalsManager;

    get notesWas() {
        return [this.args.was?.notes].filter(Boolean);
    }

    get metaWas() {
        return [this.args.was?.meta].filter(Boolean);
    }

    /** A file of an order that is there already is gone at once, so it asks. */
    @task *removeFile(file) {
        if (this.args.resource.isNew) {
            yield file.destroyRecord();
            return;
        }
        yield this.modalsManager.confirm({
            title: `Remove ${file.original_filename}?`,
            body: 'It is taken off the order at once and cannot be brought back.',
            acceptButtonText: 'Remove file',
            acceptButtonType: 'danger',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await file.destroyRecord();
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    get notesLine() {
        return this.args.resource.notes?.trim() || 'None';
    }

    get filesLine() {
        const count = this.args.resource.files?.length ?? 0;
        if (this.uploadQueue.length) {
            return 'Uploading…';
        }
        return count ? `${count} ${count === 1 ? 'file' : 'files'}` : 'None';
    }

    iconFor(file) {
        return isImageFile(file) ? 'image' : 'file-lines';
    }

    get metaLine() {
        const count = Object.keys(this.args.resource.meta ?? {}).length;
        return count ? `${count} ${count === 1 ? 'key' : 'keys'}` : 'None';
    }
}
