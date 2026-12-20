import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { placeMarkerCard, shiftIntoView } from '../../utils/marker-card-placement';

/** How far a card or label keeps from the edges of its area, in px. */
const MARGIN = 12;

/**
 * `Map::MarkerCards`: draws a map's `MarkerCards` (utils/marker-cards) over it: the label, the
 * card and the ring of the marker it belongs to.
 *
 * It lies over the map element and fills it, so both map providers share it. While something is
 * shown its place is read from the map once a frame and written straight to the element, so the
 * card follows a moving marker, a pan or a zoom without rendering anything again.
 *
 * @arg cards     The map's MarkerCards
 * @arg menuFor   `(entry) => items`, for the card's ⋯
 * @arg plain     True for a map that is not the canvas backdrop: the whole of it is in view
 */
export default class MapMarkerCardsComponent extends Component {
    @service mapManager;

    element = null;
    parts = {};
    #frame = null;
    #area = null;
    /** The card was opened to stay and the map may still have to make room for it. */
    #needsRoom = false;

    get openTitle() {
        const { record, card } = this.args.cards.open?.entry ?? {};
        return card?.name ?? record?.displayName ?? record?.name ?? record?.address;
    }

    willDestroy() {
        super.willDestroy(...arguments);
        cancelAnimationFrame(this.#frame);
        document.removeEventListener('keydown', this.onKeydown);
    }

    @action setup(element) {
        this.element = element;
        document.addEventListener('keydown', this.onKeydown);
    }

    @action hold(name, element) {
        this.parts[name] = element;
        this.follow();
    }

    @action changed() {
        this.#area = null;
        this.#needsRoom = this.args.cards.isPinned;
        this.follow();
    }

    /** Esc closes the card, unless what has the focus elsewhere uses the key itself. */
    @action onKeydown(event) {
        const { cards } = this.args;
        if (event.key !== 'Escape' || event.defaultPrevented || !(cards.open || cards.hovered)) {
            return;
        }
        if (document.activeElement?.closest?.('input, textarea, select, [contenteditable="true"], [role="dialog"]:not(.fleetops-marker-card)')) {
            return;
        }
        cards.close();
    }

    @action follow() {
        cancelAnimationFrame(this.#frame);
        if (this.isDestroying || !this.element) {
            return;
        }

        const { cards } = this.args;
        if (!cards.open && !cards.hovered) {
            return;
        }

        if (cards.open) {
            this.#placeCard(cards.open);
        }
        if (cards.hovered) {
            this.#place(this.parts.label, cards.boxOfTarget(cards.hovered));
        }
        this.#frame = requestAnimationFrame(this.follow);
    }

    /** The part of the map in view, from its own top left. */
    #viewArea() {
        if (!this.#area) {
            const bounds = this.element.getBoundingClientRect();
            const seen = this.args.plain ? null : this.mapManager.viewArea();
            this.#area = {
                left: (seen ? seen.left - bounds.left : 0) + MARGIN,
                top: (seen ? seen.top - bounds.top : 0) + MARGIN,
                right: (seen ? seen.right - bounds.left : bounds.width) - MARGIN,
                bottom: (seen ? seen.bottom - bounds.top : bounds.height) - MARGIN,
            };
        }

        return this.#area;
    }

    #placeCard(target) {
        const { card, ring } = this.parts;
        const box = this.args.cards.boxOfTarget(target);
        const placed = this.#place(card, box);

        if (ring?.isConnected) {
            // An area or a line has no picture to ring.
            ring.style.visibility = placed && !target.at ? 'visible' : 'hidden';
            if (placed) {
                ring.style.transform = `translate(${box.x}px, ${box.y}px)`;
                const [width, height] = [box.right - box.left, box.bottom - box.top];
                const size = Math.max(width, height);
                // Round, but along a marker that is a chip with a name.
                ring.style.setProperty('--marker-size', `${size}px`);
                ring.style.setProperty('--marker-height', `${width > height * 1.5 ? height : size}px`);
            }
        }
        if (placed && this.#needsRoom) {
            this.#needsRoom = false;
            this.#makeRoom(box, card, placed);
        }
    }

    /** Puts an element by its marker, or hides it while the marker is out of the map's sight. */
    #place(element, box) {
        if (!element?.isConnected) {
            return null;
        }

        const { clientWidth, clientHeight } = this.element;
        if (!box || box.right < 0 || box.bottom < 0 || box.left > clientWidth || box.top > clientHeight) {
            element.style.visibility = 'hidden';
            return null;
        }

        const size = { width: element.offsetWidth, height: element.offsetHeight };
        const placed = placeMarkerCard(box, size, this.#viewArea());
        element.dataset.side = placed.side;
        element.style.setProperty('--arrow', `${placed.arrow}px`);
        element.style.transform = `translate(${Math.round(placed.left)}px, ${Math.round(placed.top)}px)`;
        element.style.visibility = 'visible';

        return { ...placed, ...size };
    }

    /** Moves the map just enough for the card to lie beside the windows over it. */
    #makeRoom(box, card, placed) {
        if (this.args.plain) {
            return;
        }

        const bounds = this.element.getBoundingClientRect();
        const row = { top: bounds.top + placed.top, bottom: bounds.top + placed.top + placed.height };
        const stretch = this.mapManager.visibleStretch(row, placed.width);
        const shift = shiftIntoView(bounds.left + box.x, placed.width, stretch);
        if (Math.abs(shift) > 1) {
            this.mapManager.panBy(-shift, 0);
        }
    }
}
