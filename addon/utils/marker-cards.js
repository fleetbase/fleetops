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
 * A target is `{ entry, stack, at }`: the marker's `{ id, type, record }` and, when several
 * markers lie on top of each other, all of theirs. An area or a line has no spot of its own,
 * so its target carries `at`, the point (`{ lat, lng }`) the pointer is on.
 *
 * What is no driver, vehicle, place or zone (a stop, a past position, a truck of Storefront)
 * says what it shows itself, as `{ id, type: 'custom', card }`. `card`, or a function that
 * returns it, is plain data, shown as text:
 *
 *   name, line, icon, tone         The label: its two lines, and its icon, else a dot in the tone
 *                                  ('on', 'stopped', 'off') or `color`; `labelName` where the label
 *                                  names it differently
 *   number, image, identifier,     The head of the card: the tile's number or picture, the
 *   online, badge, note            quiet text after the name, and what stands under it
 *   badgeTone                      'ok', 'warn', 'bad' or 'info'; grey without
 *   live, facts, menu, actions     As `Resource::Summary` takes them
 *   opens: { record, type }        What Open opens; or `onOpen`
 *   point: { lat, lng }            Where Center goes
 *   labelOnly                      There is no card, only a label
 *   alone                          Never listed in a stack with its neighbours
 *   onClick                        A click does this, and the card comes by resting on it
 */
export default class MarkerCards {
    @tracked hovered = null;
    @tracked open = null;
    @tracked isPinned = false;

    entries = new Map();
    #hoverTimer = null;
    #leaveTimer = null;
    #clicked = null;

    /**
     * @param {Object} options
     * @param {Function} options.boxOf `(id) => box|null`, see `markerBoxAt`
     * @param {Function} [options.isShown] `(entry) => Boolean`
     * @param {Function} [options.boxAt] `({ lat, lng }) => box|null`, for areas and lines
     * @param {Function} [options.onOpen] `(entry)`: the Open of a record's card; without it there is none
     * @param {Function} [options.onCenter] `(entry)`: the card's Center; without it there is none
     */
    constructor({ boxOf, boxAt = () => null, isShown = () => true, onOpen = null, onCenter = null }) {
        this.boxOf = boxOf;
        this.boxAt = boxAt;
        this.isShown = isShown;
        this.onOpen = onOpen;
        this.onCenter = onCenter;
    }

    add(type, record) {
        this.entries.set(record.id, { id: record.id, type, record });
    }

    /**
     * A marker, area or line that says itself what it shows; see above. One that stands for a
     * driver, vehicle or place under another id is `{ record, type, onClick }` and gets its card.
     */
    addCard(id, card) {
        if (card.record) {
            this.entries.set(id, { id, type: card.type, record: card.record, onClick: card.onClick ?? null });
            return;
        }

        this.entries.set(id, {
            id,
            type: 'custom',
            get card() {
                return typeof card === 'function' ? card() : card;
            },
        });
    }

    /** Where a target is drawn now. */
    boxOfTarget({ entry, at }) {
        return at ? this.boxAt(at) : this.boxOf(entry.id);
    }

    remove(id) {
        this.entries.delete(id);
        if (this.hovered?.entry.id === id) this.leave();
        if (this.open?.entry.id === id) this.close();
    }

    #targetOf(id, at = null) {
        const entry = this.entries.get(id);
        if (entry && at) {
            return { entry, stack: null, at };
        }

        const box = entry && !entry.card?.alone ? this.boxOf(id) : null;
        if (!box) {
            return entry ? { entry, stack: null } : null;
        }

        const stack = [entry];
        for (const other of this.entries.values()) {
            if (other === entry || isSameUnit(entry, other) || other.card?.alone || other.card?.labelOnly || !this.isShown(other)) continue;
            const otherBox = this.boxOf(other.id);
            if (otherBox && Math.hypot(otherBox.x - box.x, otherBox.y - box.y) < STACK_DISTANCE) {
                stack.push(other);
            }
        }

        return { entry, stack: stack.length > 1 ? stack : null };
    }

    /** @param {{lat: Number, lng: Number}} [at] Where the pointer is, on an area or a line */
    enter = (id, at = null) => {
        cancel(this.#hoverTimer);
        if (this.open?.entry.id === id) {
            cancel(this.#leaveTimer);
            return;
        }

        this.hovered = this.#targetOf(id, at);
        // An area is crossed on the way to everything inside it: only a click opens its card.
        if (this.hovered && !at && !this.hovered.entry.card?.labelOnly && !(this.open && this.isPinned)) {
            this.#hoverTimer = later(this, this.#showHovered, CARD_HOVER_MS);
        }
    };

    /** The pointer moved on along an area or a line: its label goes with it. */
    moveTo = (id, at) => {
        if (this.hovered?.entry.id === id) {
            this.hovered.at = at;
        } else {
            this.enter(id, at);
        }
    };

    /** @param {String} [id] Only if this is what the pointer was on */
    leave = (id) => {
        if (typeof id === 'string' && this.hovered && this.hovered.entry.id !== id) {
            return;
        }

        cancel(this.#hoverTimer);
        this.hovered = null;
        this.#closeSoon();
    };

    #showHovered() {
        if (this.hovered) {
            this.#show(this.hovered, false);
        }
    }

    /**
     * @param {{lat: Number, lng: Number}} [at] Where on an area or a line
     * @param {Event} [domEvent] The click, when the map will hear of it too
     */
    click = (id, at = null, domEvent = null) => {
        this.#clicked = domEvent;
        const { card, onClick = card?.onClick } = this.entries.get(id) ?? {};
        if (onClick) {
            this.close();
            onClick();
            return;
        }
        if (card?.labelOnly) {
            this.hovered = this.#targetOf(id, at);
            return;
        }
        if (this.open?.entry.id === id && this.isPinned) {
            this.close();
            return;
        }

        this.show(id, at);
    };

    /** The map was clicked: the card closes, unless the click was on an area or a line and came through. */
    mapClicked = (event) => {
        const through = this.#clicked && event?.originalEvent === this.#clicked;
        this.#clicked = null;
        if (!through) {
            this.close();
        }
    };

    /** Open a marker's card to stay. Returns whether the marker is here. */
    show(id, at = null) {
        const target = this.open?.entry.id === id && !at ? this.open : this.#targetOf(id, at);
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

    dispose() {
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
