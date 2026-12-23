import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/**
 * `Map::Drawer::Toolbar` — a Scope tab's search and filters. On the canvas they render into the
 * Scope header beside the tabs (`mapDrawer.toolbarSlot`), as the Routes tab's do; elsewhere they
 * keep a row of their own above the tab's list.
 */
export default class MapDrawerToolbarComponent extends Component {
    @service mapDrawer;

    get target() {
        return this.mapDrawer.toolbarSlot ?? null;
    }
}
