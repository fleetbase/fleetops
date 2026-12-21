import OrderFormDocumentsComponent from './documents';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';

/** F1 · What travels with the order: the driver's notes, files and metadata, a line each. */
export default class OrderFormCanvasDocumentsComponent extends OrderFormDocumentsComponent {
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
