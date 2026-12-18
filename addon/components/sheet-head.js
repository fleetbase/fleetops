import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { scheduleOnce } from '@ember/runloop';

const DETAILS_ROUTE = /\.details$/;

/**
 * `SheetHead` — the B2 detail sheet header on the canvas: a 52px tile (the
 * record's photo, else its kind as an icon), the title with a muted meta line,
 * a row of pills, then the panel's header actions.
 *
 * - `@title`, `@meta` (built with `metaLine`), `@icon`, `@photoUrl`
 * - `@pills`: `[{ key, label, tone }]` (`utils/sheet-pills`), tone ok, info, warn, critical or neutral
 * - `@header`: the panel header component's own args, forwarded to the header actions
 *
 * The block is yielded into the header actions; a `pills` block follows `@pills` in their row.
 *
 * While shown, it names the record in the context bar: a page left on the
 * default crumbs ends in "Details", which also titles its workspace tab, so that
 * last crumb takes `@title` instead. Pages that set their own crumbs keep them.
 */
export default class SheetHeadComponent extends Component {
    @service canvasShell;

    /** The crumbs this sheet set, to tell them from a page's own. */
    #crumbs = null;

    get contextBar() {
        return this.canvasShell?.contextBar ?? null;
    }

    /** Runs after render: the context bar is drawn in the same render pass. */
    @action nameRecordCrumb() {
        scheduleOnce('afterRender', this, this.applyRecordCrumb);
    }

    applyRecordCrumb() {
        if (this.isDestroying || this.isDestroyed) {
            return;
        }

        const contextBar = this.contextBar;
        const title = this.args.title ? String(this.args.title) : '';
        if (!contextBar || !title) {
            return;
        }

        if (contextBar.hasCustomCrumbs && contextBar.crumbs !== this.#crumbs) {
            return;
        }

        const crumbs = contextBar.defaultCrumbs ?? [];
        const last = crumbs[crumbs.length - 1];
        if (!last || !DETAILS_ROUTE.test(String(last.route ?? ''))) {
            return;
        }

        contextBar.setCrumbs([...crumbs.slice(0, -1), { ...last, label: title }]);
        this.#crumbs = contextBar.crumbs;
    }

    willDestroy() {
        super.willDestroy(...arguments);

        const contextBar = this.contextBar;
        if (contextBar && this.#crumbs && contextBar.crumbs === this.#crumbs) {
            contextBar.setCrumbs(null);
        }
    }
}
