import { tracked } from '@glimmer/tracking';
import { cancel, later } from '@ember/runloop';

/** How long the pointer rests on a marker before its label gives way to the full card. */
export const CARD_HOVER_MS = 1000;

/** How long a card opened by hovering waits for the pointer on its way from the marker to the card. */
export const CARD_LEAVE_MS = 300;

/** Markers whose centres are nearer than this lie on top of each other, in px. */
const STACK_DISTANCE = 12;

/**
 * The label and the card of one map's markers, whatever draws the map.
 *
 * Pointing at a marker shows its label; resting on it for a second, or clicking it, its card.
 * A card opened by hovering closes when the pointer leaves both; one that was clicked, or
 * clicked into, stays until ✕, Esc, the marker again or an empty spot on the map. Only one
 * card is open at a time, and one that stays is not replaced by hovering another marker.
 *
 * A target is `{ entry, stack }`: the marker's `{ id, type, record }` and, when several
 * markers lie on top of each other, all of theirs.
 */
export default class MarkerCards {
    @tracked hovered = null;
    @tracked open = null;
    @tracked isPinned = false;

    entries = new Map();
    #hoverTimer = null;
    #leaveTimer = null;

    /**
     * @param {Object} options
     * @param {Function} options.boxOf `(id) => box|null`, see `markerBoxAt`
     * @param {Function} [options.isShown] `(entry) => Boolean`
     * @param {Function} [options.onOpen] `(entry)`: the card's Open
     */
    constructor({ boxOf, isShown = () => true, onOpen = () => {} }) {
        this.boxOf = boxOf;
        this.isShown = isShown;
        this.onOpen = onOpen;
    }

    add(type, record) {
        this.entries.set(record.id, { id: record.id, type, record });
    }

    remove(id) {
        this.entries.delete(id);
        if (this.hovered?.entry.id === id) this.leave();
        if (this.open?.entry.id === id) this.close();
    }

    #targetOf(id) {
        const entry = this.entries.get(id);
        const box = entry ? this.boxOf(id) : null;
        if (!box) {
            return entry ? { entry, stack: null } : null;
        }

        const stack = [entry];
        for (const other of this.entries.values()) {
            if (other === entry || isSameUnit(entry, other) || !this.isShown(other)) continue;
            const otherBox = this.boxOf(other.id);
            if (otherBox && Math.hypot(otherBox.x - box.x, otherBox.y - box.y) < STACK_DISTANCE) {
                stack.push(other);
            }
        }

        return { entry, stack: stack.length > 1 ? stack : null };
    }

    enter = (id) => {
        cancel(this.#hoverTimer);
        if (this.open?.entry.id === id) {
            cancel(this.#leaveTimer);
            return;
        }

        this.hovered = this.#targetOf(id);
        if (this.hovered && !(this.open && this.isPinned)) {
            this.#hoverTimer = later(this, this.#showHovered, CARD_HOVER_MS);
        }
    };

    leave = () => {
        cancel(this.#hoverTimer);
        this.hovered = null;
        this.#closeSoon();
    };

    #showHovered() {
        if (this.hovered) {
            this.#show(this.hovered, false);
        }
    }

    click = (id) => {
        if (this.open?.entry.id === id && this.isPinned) {
            this.close();
            return;
        }

        this.show(id);
    };

    /** Open a marker's card to stay. Returns whether the marker is here. */
    show(id) {
        const target = this.open?.entry.id === id ? this.open : this.#targetOf(id);
        if (!target) {
            return false;
        }

        this.#show(target, true);
        return true;
    }

    /** One of a stack was picked from its list. */
    pick = (entry) => {
        this.#show({ entry, stack: null }, true);
    };

    #show(target, pinned) {
        cancel(this.#hoverTimer);
        cancel(this.#leaveTimer);
        this.hovered = null;
        this.isPinned = pinned;
        this.open = target;
    }

    /** The pointer reached the card. */
    hold = () => {
        cancel(this.#leaveTimer);
    };

    /** The pointer left the card. */
    release = () => {
        this.#closeSoon();
    };

    /** The card was clicked into: it stays. */
    pin = () => {
        if (this.open) {
            this.isPinned = true;
        }
    };

    #closeSoon() {
        cancel(this.#leaveTimer);
        if (this.open && !this.isPinned) {
            this.#leaveTimer = later(this, this.#closeUnpinned, CARD_LEAVE_MS);
        }
    }

    #closeUnpinned() {
        if (!this.isPinned) {
            this.close();
        }
    }

    close = () => {
        cancel(this.#hoverTimer);
        cancel(this.#leaveTimer);
        this.hovered = null;
        this.open = null;
        this.isPinned = false;
    };

    destroy() {
        this.close();
        this.entries.clear();
    }
}

/** A driver and the vehicle they drive share a spot by nature: that is one thing to look at, not a pile. */
function isSameUnit(a, b) {
    const driver = a.type === 'driver' ? a : b.type === 'driver' ? b : null;
    const vehicle = a.type === 'vehicle' ? a : b.type === 'vehicle' ? b : null;

    return Boolean(driver && vehicle && driver.record.vehicle_uuid && driver.record.vehicle_uuid === vehicle.id);
}
