import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/**
 * Base for a detail panel header that renders the B2 `SheetHead` on the canvas
 * and its own classic header otherwise. Subclasses add `sheetMeta` and
 * `sheetPills` (`utils/sheet-pills`).
 */
export default class SheetPanelHeaderComponent extends Component {
    @service canvasShell;

    get isCanvas() {
        return this.canvasShell?.isCanvas === true;
    }
}
