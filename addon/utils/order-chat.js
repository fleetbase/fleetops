import { tracked } from '@glimmer/tracking';
import { format, isSameDay, isSameYear, isValid, subDays } from 'date-fns';

/**
 * An order's threads: the organisation with its customer, with its driver, and all three. When its
 * stops are for other customers too, each of those has one more; the summary lists them.
 */
export const CHAT_KINDS = ['customer', 'dispatch', 'group'];

/** Every thread an order has, by its summary: `customers` are those of its stops. */
export function chatKinds(summary) {
    return [...CHAT_KINDS, ...(summary?.customers ?? []).map(({ kind }) => kind)];
}

/** What a thread is about: a stop's customer is a customer. */
export function chatRole(kind) {
    return CHAT_KINDS.includes(kind) ? kind : 'customer';
}

/** The server refuses anything longer. */
export const MAX_MESSAGE_LENGTH = 2000;

/** Several events come with one message or one reading: they are answered once. */
const SETTLE_MS = 250;
const RETRY_MS = 2000;

const timeOf = (message) => {
    const at = message?.created_at ? new Date(message.created_at) : null;
    return at && isValid(at) ? at : null;
};

/**
 * A thread as it is read: its messages with a line before each day's first, and the sender's name
 * before the first of theirs in a row, unless it is clear who they are.
 *
 * @param {Object[]} messages Oldest first, as the server lists them
 * @param {{ now?: Date, today: String, yesterday: String, kind: String }} options
 * @returns {Array<{type: 'day', key, label}|{type: 'message', key, message, time, showsSender}>}
 */
export function chatItems(messages, { now = new Date(), today, yesterday, kind } = {}) {
    const items = [];
    let day = null;
    let sender = null;

    for (const message of messages ?? []) {
        const at = timeOf(message);
        if (at && (!day || !isSameDay(at, day))) {
            day = at;
            sender = null;
            const label = isSameDay(at, now) ? today : isSameDay(at, subDays(now, 1)) ? yesterday : format(at, isSameYear(at, now) ? 'EEE d MMM' : 'd MMM yyyy');
            items.push({ type: 'day', key: `day:${format(at, 'yyyy-MM-dd')}`, label });
        }

        const from = message.system ? null : (message.sender?.id ?? message.sender?.name);
        // With one person, only a colleague's messages need a name.
        const needsName = !message.is_mine && !message.system && (kind === 'group' || message.sender?.role === 'store');
        items.push({ type: 'message', key: message.id, message, time: at ? format(at, 'HH:mm') : '', showsSender: needsName && from !== sender });
        sender = from;
    }

    return items;
}

/** The thread to open first: one with something unread, else the last written in, else whoever can be written to. */
export function firstThread(summary, { hasDriver = false, hasCustomer = true } = {}) {
    const lastAt = (kind) => timeOf(summary?.last_messages?.[kind])?.getTime() ?? 0;
    const newest = (kinds) => [...kinds].sort((a, b) => lastAt(b) - lastAt(a))[0];
    const unread = chatKinds(summary).filter((kind) => summary?.unread?.[kind]);
    const written = chatKinds(summary).filter(lastAt);

    return newest(unread) ?? newest(written) ?? (hasCustomer || !hasDriver ? 'customer' : 'dispatch');
}

/**
 * One order's chats, shared by everything that shows them: the order's Chat button and the chat
 * itself, wherever each is. It counts what is unread and hears of new messages while anything
 * holds it (`hold`/`letGo`), and loads and reads the thread on screen while a chat is
 * (`show`/`hide`). Drafts stay for as long as the page does.
 */
export default class OrderChat {
    @tracked kind = 'customer';
    @tracked summary = null;
    @tracked threads = {};
    @tracked drafts = {};
    /** What went wrong, by kind: `{ [kind]: 'load'|'send' }`. */
    @tracked problems = {};
    @tracked sending = null;

    #order;
    #fetch;
    #socket;
    #companyId;
    #holders = 0;
    #shown = 0;
    #picked = false;
    #loads = {};
    #channels = new Map();
    #settling = null;

    constructor({ order, fetch, socket, companyId }) {
        this.#order = order;
        this.#fetch = fetch;
        this.#socket = socket;
        this.#companyId = companyId;
    }

    get unread() {
        return this.summary?.unread_total ?? 0;
    }

    get thread() {
        return this.threads[this.kind] ?? null;
    }

    get draft() {
        return this.drafts[this.kind] ?? '';
    }

    get isShown() {
        return this.#shown > 0;
    }

    /** @returns {Promise|null} the summary being loaded, for whoever is the first to hold it */
    hold() {
        if (++this.#holders > 1) {
            return null;
        }
        window.addEventListener('focus', this.#looked);
        this.#listen(`company.${this.#companyId}`, this.#companyEvent);
        return this.refresh();
    }

    letGo() {
        if (--this.#holders > 0) {
            return;
        }
        window.removeEventListener('focus', this.#looked);
        clearTimeout(this.#settling);
        this.#channels.forEach((consumer) => consumer?.kill?.());
        this.#channels.clear();
        this.#picked = false;
    }

    async show() {
        this.#shown++;
        const summary = this.hold();
        if (!this.#picked) {
            // Where to start is in the summary; without it, the customer.
            await (summary ?? this.refresh());
            if (!this.#picked) {
                this.kind = firstThread(this.summary, { hasDriver: Boolean(this.#order.driver_assigned_uuid), hasCustomer: Boolean(this.#order.customer_uuid) });
            }
        }
        this.load();
    }

    hide() {
        this.#shown--;
        this.letGo();
    }

    /** The thread with a customer: the order's own, else the one for the customer of a stop. */
    kindFor(customerId) {
        return (this.summary?.customers ?? []).find(({ id }) => id === customerId)?.kind ?? 'customer';
    }

    pick = (kind) => {
        this.#picked = true;
        if (this.kind !== kind) {
            this.kind = kind;
            this.load();
        }
    };

    write(text) {
        this.drafts = { ...this.drafts, [this.kind]: text };
        if (this.problems[this.kind] === 'send') {
            this.#problem(this.kind, null);
        }
    }

    async refresh() {
        try {
            this.summary = await this.#fetch.get(this.#path());
            for (const kind of chatKinds(this.summary)) {
                const uuid = this.summary?.channels?.[kind]?.uuid;
                if (uuid && this.#holders > 0) {
                    this.#listen(`chat.${uuid}`, this.#threadEvent);
                }
            }
        } catch {
            // What was known stands; opening a thread says when it cannot be loaded.
        }
    }

    /** Load the thread on screen, and read it. */
    async load(kind = this.kind) {
        const load = (this.#loads[kind] = (this.#loads[kind] ?? 0) + 1);
        try {
            const thread = await this.#fetch.get(this.#path(kind));
            if (this.#loads[kind] !== load) {
                return;
            }
            this.threads = { ...this.threads, [kind]: thread };
            this.#problem(kind, null);
            await this.#read(kind);
        } catch {
            if (this.#loads[kind] === load) {
                this.#problem(kind, 'load');
            }
        }
    }

    /** Send what is written. It stays in the box until the server has it. */
    async send() {
        const { kind } = this;
        const draft = this.drafts[kind] ?? '';
        const content = draft.trim();
        if (!content || this.sending) {
            return false;
        }

        this.sending = kind;
        this.#problem(kind, null);
        try {
            const { message } = await this.#fetch.post(this.#path(kind, 'messages'), { content });
            if (this.drafts[kind] === draft) {
                this.drafts = { ...this.drafts, [kind]: '' };
            }
            const thread = this.threads[kind];
            const messages = thread?.chat?.messages ?? [];
            // Unless the socket was quicker.
            if (thread?.chat && !messages.some(({ id }) => id === message.id)) {
                this.threads = { ...this.threads, [kind]: { ...thread, chat: { ...thread.chat, messages: [...messages, message] } } };
            }
            if (!thread?.chat) {
                this.load(kind);
            }
            this.refresh();
            return true;
        } catch {
            this.#problem(kind, 'send');
            return false;
        } finally {
            this.sending = null;
        }
    }

    async #read(kind) {
        const thread = this.threads[kind];
        if (!thread?.chat?.unread_count || !this.isShown || kind !== this.kind || document.visibilityState === 'hidden') {
            return;
        }
        try {
            await this.#fetch.post(this.#path(kind, 'read'));
            await this.refresh();
        } catch {
            // Still unread: the next look tries again.
        }
    }

    #looked = () => {
        this.refresh();
        if (this.isShown) {
            this.load();
        }
    };

    #threadEvent = () => {
        clearTimeout(this.#settling);
        this.#settling = setTimeout(this.#looked, SETTLE_MS);
    };

    /** A thread started elsewhere, in the customer's or the driver's app or in Storefront. */
    #companyEvent = ({ event, data } = {}) => {
        const meta = data?.meta;
        if (event === 'chat_channel.created' && meta && (meta.order_public_id === this.#order.public_id || meta.storefront_order_uuid === this.#order.id)) {
            this.#threadEvent();
        }
    };

    /** Through a consumer of its own: others read the company's channel too, so it stays subscribed. */
    async #listen(name, onMessage) {
        if (!this.#socket || this.#channels.has(name)) {
            return;
        }
        this.#channels.set(name, null);
        while (this.#channels.has(name)) {
            try {
                const consumer = this.#socket.instance().subscribe(name).createConsumer();
                this.#channels.set(name, consumer);
                for await (const message of consumer) {
                    if (this.#channels.get(name) !== consumer) {
                        return;
                    }
                    onMessage(message ?? {});
                }
                if (this.#channels.get(name) !== consumer) {
                    return;
                }
            } catch {
                // The connection dropped: it is subscribed again below.
            }
            await new Promise((resolve) => setTimeout(resolve, RETRY_MS));
        }
    }

    #problem(kind, problem) {
        this.problems = { ...this.problems, [kind]: problem };
    }

    #path(...parts) {
        return ['orders', this.#order.public_id, 'chat', ...parts].join('/');
    }
}
