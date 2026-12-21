import { module, test } from 'qunit';
import { settled } from '@ember/test-helpers';
import OrderChat, { chatItems, chatRole, firstThread } from '@fleetbase/fleetops-engine/utils/order-chat';

const NOW = new Date(2026, 11, 20, 15, 0);
const at = (day, hour, month = 11) => new Date(2026, month, day, hour, 5).toISOString();
const says = (id, role, created_at, more = {}) => ({ id, content: id, sender: { id: role, role, name: role }, is_mine: false, created_at, ...more });
const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

/** A chat whose server answers from `answers`, by path, and records what it was asked. */
function chatWith(answers = {}) {
    const asked = [];
    const answer = (method) => async (path, body) => {
        asked.push(`${method} ${path}`);
        const reply = answers[`${method} ${path}`];
        if (reply instanceof Error) throw reply;
        return typeof reply === 'function' ? reply(body) : reply;
    };
    const order = { id: 'uuid-1', public_id: 'order_1', driver_assigned_uuid: 'driver-1', customer_uuid: 'contact-1' };
    return { asked, chat: new OrderChat({ order, fetch: { get: answer('GET'), post: answer('POST') }, socket: null, companyId: 'company-1' }) };
}

module('Unit | Utility | order-chat', function () {
    test('a thread has a line before each day and a name where it is needed', function (assert) {
        const messages = [
            says('a', 'customer', at(2, 9)),
            says('b', 'customer', at(19, 9)),
            says('c', 'customer', at(20, 9)),
            says('d', 'driver', at(20, 10)),
            says('e', 'me', at(20, 11), { is_mine: true }),
        ];
        const read = (kind) =>
            chatItems(messages, { now: NOW, today: 'Today', yesterday: 'Yesterday', kind }).map((item) => (item.type === 'day' ? item.label : `${item.key}${item.showsSender ? '*' : ''}`));

        assert.deepEqual(read('group'), ['Wed 2 Dec', 'a*', 'Yesterday', 'b*', 'Today', 'c*', 'd*', 'e']);
        assert.deepEqual(read('customer'), ['Wed 2 Dec', 'a', 'Yesterday', 'b', 'Today', 'c', 'd', 'e']);
        assert.deepEqual(
            chatItems([says('a', 'store', at(20, 9)), says('b', 'store', at(20, 10))], { now: NOW, kind: 'customer' })
                .slice(1)
                .map((item) => item.showsSender),
            [true, false],
            'a colleague is named, once'
        );
        assert.deepEqual(chatItems(undefined), []);
    });

    test('it opens on what is unread, else what was written in last, else whoever there is', function (assert) {
        const last = { dispatch: { created_at: at(1, 1) }, group: { created_at: at(2, 1) } };
        assert.strictEqual(firstThread({ unread: { dispatch: 1 }, last_messages: last }), 'dispatch');
        assert.strictEqual(firstThread({ unread: {}, last_messages: last }), 'group');
        assert.strictEqual(firstThread(null, { hasDriver: true, hasCustomer: true }), 'customer');
        assert.strictEqual(firstThread(null, { hasDriver: true, hasCustomer: false }), 'dispatch');
    });

    test('each other customer the stops are for has a thread', async function (assert) {
        const summary = { unread: { 'customer-b': 2 }, unread_total: 2, channels: {}, customers: [{ kind: 'customer-b', id: 'b', name: 'Bea' }] };
        const { chat, asked } = chatWith({ 'GET orders/order_1/chat': summary, 'GET orders/order_1/chat/customer-b': { can_write: true, chat: null } });
        assert.strictEqual(firstThread(summary), 'customer-b');
        assert.strictEqual(chatRole('customer-b'), 'customer');

        await chat.show();
        assert.strictEqual(chat.kind, 'customer-b');
        assert.strictEqual(chat.kindFor('b'), 'customer-b');
        assert.strictEqual(chat.kindFor('contact-1'), 'customer', 'the one of the order');
        await tick();
        assert.true(asked.includes('GET orders/order_1/chat/customer-b'));
        chat.hide();
    });

    test('a thread is read only while it is on screen', async function (assert) {
        const thread = { can_write: true, chat: { id: 'chat_1', unread_count: 2, messages: [] } };
        const { chat, asked } = chatWith({
            'GET orders/order_1/chat': { unread: { customer: 2 }, unread_total: 2, channels: {} },
            'GET orders/order_1/chat/customer': thread,
            'POST orders/order_1/chat/customer/read': { read: 2 },
        });

        chat.hold();
        await tick();
        assert.strictEqual(chat.unread, 2);
        assert.deepEqual(asked, ['GET orders/order_1/chat'], 'counting reads nothing');

        chat.show();
        await tick();
        assert.strictEqual(asked.filter((path) => path.startsWith('POST')).length, 1);
        chat.hide();
        chat.letGo();
        assert.false(chat.isShown);
        await settled();
    });

    test('it hears of a thread started elsewhere, and of messages in it', async function (assert) {
        const channels = {};
        const socket = {
            instance: () => ({
                subscribe: (name) => ({
                    createConsumer() {
                        let wake = null;
                        const queue = [];
                        channels[name] = { say: (message) => (queue.push({ value: message, done: false }), wake?.()) };
                        const next = async () => {
                            while (!queue.length) await new Promise((resolve) => (wake = resolve));
                            return queue.shift();
                        };
                        return { [Symbol.asyncIterator]: () => ({ next }), kill: () => (queue.push({ done: true }), wake?.()) };
                    },
                }),
            }),
        };
        let summary = { unread_total: 0, channels: {} };
        const order = { id: 'uuid-1', public_id: 'order_1' };
        const chat = new OrderChat({ order, socket, companyId: 'company-1', fetch: { get: async () => summary } });
        const settle = () => new Promise((resolve) => setTimeout(resolve, 320));

        chat.hold();
        await tick();
        summary = { unread_total: 1, channels: { customer: { uuid: 'c1' } } };
        channels['company.company-1'].say({ event: 'chat_channel.created', data: { meta: { order_public_id: 'order_2' } } });
        await settle();
        assert.strictEqual(chat.unread, 0, 'another order');

        channels['company.company-1'].say({ event: 'chat_channel.created', data: { meta: { storefront_order_uuid: 'uuid-1' } } });
        await settle();
        assert.strictEqual(chat.unread, 1);

        summary = { ...summary, unread_total: 2 };
        channels['chat.c1'].say({ event: 'chat_message.created' });
        await settle();
        assert.strictEqual(chat.unread, 2);

        chat.letGo();
    });

    test('a message that was not sent stays in the box', async function (assert) {
        const answers = {
            'GET orders/order_1/chat': { channels: {} },
            'GET orders/order_1/chat/customer': { can_write: true, chat: { id: 'chat_1', unread_count: 0, messages: [] } },
            'POST orders/order_1/chat/customer/messages': new Error('offline'),
        };
        const { chat } = chatWith(answers);
        await chat.load();
        chat.write('On its way');

        assert.false(await chat.send());
        assert.strictEqual(chat.draft, 'On its way');
        assert.strictEqual(chat.problems.customer, 'send');

        answers['POST orders/order_1/chat/customer/messages'] = ({ content }) => ({ message: { id: 'm1', content } });
        assert.true(await chat.send());
        assert.strictEqual(chat.draft, '');
        assert.deepEqual(chat.thread.chat.messages, [{ id: 'm1', content: 'On its way' }]);
        assert.notOk(chat.problems.customer);

        chat.write('   ');
        assert.false(await chat.send(), 'nothing to send');
    });

    test('opening the chat by itself asks for the summary once', async function (assert) {
        const { chat, asked } = chatWith({ 'GET orders/order_1/chat': { unread: {}, unread_total: 0, channels: {} } });
        chat.show();
        await tick();
        assert.strictEqual(asked.filter((call) => call === 'GET orders/order_1/chat').length, 1);

        // Held already, by the Chat button: what it knows may be old.
        chat.hide();
        chat.hold();
        await tick();
        chat.show();
        await tick();
        assert.strictEqual(asked.filter((call) => call === 'GET orders/order_1/chat').length, 3);
        chat.hide();
        chat.letGo();
    });
});
