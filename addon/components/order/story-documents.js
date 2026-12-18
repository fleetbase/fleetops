import OrderDetailsDocumentsComponent from './details/documents';
import isImageFile from '@fleetbase/ember-ui/utils/is-image-file';

/** X3 · Documents: the order's files as chips; drop files on the section (or choose them) to upload. */
export default class OrderStoryDocumentsComponent extends OrderDetailsDocumentsComponent {
    iconFor(file) {
        return isImageFile(file) ? 'camera' : 'file-lines';
    }
}
