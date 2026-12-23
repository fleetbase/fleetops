import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { next } from '@ember/runloop';

/**
 * F1 · What the new order says over the map: the route's distance, time and end at the bottom
 * left, a shorter order to apply, and the place being picked or moved. It is outside the sheet,
 * on the canvas, and hides with the sheet's window.
 */
export default class OrderFormCanvasMapComponent extends Component {
    @tracked host = null;
    @tracked isAway = false;
    #observer = null;

    @action setup(anchor) {
        const host = document.querySelector('.fb-canvas:not([data-console-layout="pane"])');
        const view = anchor.closest('.fb-window');
        if (view) {
            this.#observer = new MutationObserver(() => (this.isAway = view.getAttribute('aria-hidden') === 'true'));
            this.#observer.observe(view, { attributes: true, attributeFilter: ['aria-hidden'] });
        }
        next(() => {
            if (!this.isDestroying) {
                this.host = host;
            }
        });
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.#observer?.disconnect();
    }

    get prompt() {
        const { kind, stop } = this.args.pick ?? {};
        return { stop: `Click the place for stop ${stop?.label}, or drag the pin`, add: 'Click the map to add a stop', moved: null }[kind] ?? null;
    }
}
