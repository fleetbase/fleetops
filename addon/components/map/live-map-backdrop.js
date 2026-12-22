import Component from '@glimmer/component';
import { action } from '@ember/object';
import { next } from '@ember/runloop';
import { getOwner } from '@ember/application';
import { backdropTargetFor } from '../../utils/canvas-shell';

/**
 * `Map::LiveMapBackdrop` — the component Fleet-Ops registers as its canvas backdrop.
 *
 * The host renders it, so it renders only the element the map goes in and
 * hands that element to the engine (see `BackdropTarget` in utils/canvas-shell).
 * The engine's application template portals `Map::BackdropLiveMap` into it, so
 * the map, its services and its provider (Leaflet, Google, custom tiles) are the
 * engine's own and stay mounted across Fleet-Ops routes.
 *
 * The holder is the rendering application instance's (`backdropTargetFor`):
 * the main page and a split view's pane each have their own.
 * Optional `@target` replaces it (tests).
 */
export default class MapLiveMapBackdropComponent extends Component {
    get target() {
        return this.args.target ?? backdropTargetFor(getOwner(this));
    }

    @action register(element) {
        // Deferred: the engine template reads the holder in the same render.
        next(() => this.target.set(element));
    }

    @action unregister(element) {
        this.target.clear(element);
    }
}
