import ActivityFeedComponent, { feedItems, feedTime } from '@fleetbase/ember-ui/components/activity-feed';
import { isArray } from '@ember/array';
import { action } from '@ember/object';

/** How a change reads on the story's rail: its icon and colour, from its activity code or title. */
const CHANGE_KINDS = [
    { match: /cancel|fail/, icon: 'ban', tone: 'critical' },
    { match: /complete|deliver|drop/, icon: 'check', tone: 'ok' },
    { match: /pick|scan|load/, icon: 'qrcode', tone: 'ok' },
    { match: /arriv/, icon: 'location-dot', tone: 'violet' },
    { match: /start|enroute|en_route|transit|driver/, icon: 'truck', tone: 'teal' },
    { match: /dispatch|assign/, icon: 'paper-plane', tone: 'indigo' },
    { match: /creat/, icon: 'plus', tone: 'neutral' },
];

const PROOF_WINDOW_MS = 15 * 60 * 1000;
const timeOf = (value) => new Date(value ?? 0).getTime() || 0;

export function changeKind(status) {
    const text = `${status?.code ?? ''} ${status?.status ?? ''}`.toLowerCase();
    return CHANGE_KINDS.find((kind) => kind.match.test(text)) ?? { icon: 'circle', tone: 'neutral' };
}

/**
 * `Order::Story` — the order's activity (V1): what is next and what is happening
 * now, then every change and comment, newest first, on one rail. A change
 * carries the proof captured with it (signature, photo, scan). Filtered to All,
 * Changes or Comments, with the comment box at the bottom; replies and deletes
 * work as in the activity feed it extends.
 *
 * - `@subject`, `@subjectType`: as for `ActivityFeed`
 * - `@order`: the order (its tracking statuses are the changes)
 * - `@lead`: `{ key, kind, title, time, detail }` shown above the history
 * - `@proofs`: the order's proofs of delivery
 *
 * The block goes beside the filter.
 */
export default class OrderStoryComponent extends ActivityFeedComponent {
    get storyFilters() {
        const labels = { all: 'All', changes: 'Changes', comments: 'Comments' };
        return ['all', 'changes', 'comments'].map((id) => ({ id, label: labels[id], isSelected: id === this.filter }));
    }

    get statuses() {
        const order = this.args.order;
        const own = order?.tracking_number_uuid;
        return (order?.tracking_statuses ?? []).filter((status) => !own || status.tracking_number_uuid === own);
    }

    get proofs() {
        return isArray(this.args.proofs) ? this.args.proofs : [];
    }

    /** Each proof goes with the change nearest it in time (within 15 minutes); the rest stand alone. */
    get changes() {
        const statuses = this.statuses;
        const changes = statuses.map((status) => ({ status, title: status.status, detail: status.details, at: status.created_at, proofs: [] }));
        const loose = [];

        for (const proof of this.proofs) {
            const at = timeOf(proof.created_at);
            let nearest = null;
            for (const change of changes) {
                const distance = Math.abs(timeOf(change.at) - at);
                if (distance <= PROOF_WINDOW_MS && (!nearest || distance < nearest.distance)) {
                    nearest = { change, distance };
                }
            }
            if (nearest) {
                nearest.change.proofs.push(proof);
            } else {
                loose.push({ status: { code: 'proof' }, title: 'Proof captured', detail: proof.remarks, at: proof.created_at, proofs: [proof] });
            }
        }

        return [...changes, ...loose];
    }

    /** Newest first, under what is next and now. */
    get storyItems() {
        const items = feedItems({ changes: this.changes, comments: this.comments, filter: this.filter })
            .reverse()
            .map((item) => {
                if (item.kind !== 'change') {
                    return item;
                }
                const kind = item.change.status?.code === 'proof' ? { icon: 'signature', tone: 'ok' } : changeKind(item.change.status);
                return { ...item, icon: kind.icon, tone: kind.tone, time: feedTime(item.at) };
            });
        const lead = this.filter === 'comments' ? [] : (this.args.lead ?? []);
        return [...lead.map((item) => ({ ...item, isLead: true })), ...items];
    }

    get emptyText() {
        return { all: 'Nothing has happened yet', changes: 'No changes yet', comments: 'No comments yet' }[this.filter];
    }

    /** The story's comment box is one line: Enter posts (⌘⏎ still does too). */
    @action onStoryKeydown(event) {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing) {
            return;
        }
        event.preventDefault();
        if (this.canSend) {
            this.send.perform();
        }
    }
}
