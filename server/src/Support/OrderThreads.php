<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatMessage;
use Fleetbase\Models\ChatParticipant;
use Fleetbase\Models\ChatReceipt;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * An order's chats as the console has them, the same three Storefront shows on its orders:
 *
 *   `customer`  the customer and the organisation (channel `meta.kind: customer`)
 *   `dispatch`  the driver and the organisation, Navigator's "Message dispatch" (`meta.kind: driver`)
 *   `group`     the customer and the driver, and whoever from the console writes there (`meta.kind: group`)
 *
 * An order whose stops are for other customers too has one more thread for each of those: the
 * customer and the organisation (`customer-<uuid>`, `meta.kind: stop_customer`). Storefront and
 * Navigator look for their own kinds only, so nobody else is shown it.
 *
 * An order has one channel of each, whichever of Fleet-Ops, Storefront and Navigator made it:
 * `channels()` finds them all. Looking never makes one; the first message does.
 */
class OrderThreads
{
    public const CUSTOMER = 'customer';
    public const DISPATCH = 'dispatch';
    public const GROUP    = 'group';
    public const KINDS    = [self::CUSTOMER, self::DISPATCH, self::GROUP];

    /** A thread with the customer of a stop is of the kind `customer-<their uuid>`. */
    protected const STOP_CUSTOMER      = 'customer-';
    protected const STOP_CUSTOMER_MARK = 'stop_customer';

    /** How many of a thread's latest messages are shown. */
    public const PAGE_SIZE = 50;

    /** Storefront finds its orders' channels, and tells their customers' app of messages, by this. */
    protected const STOREFRONT_ORDER = 'storefront_order_uuid';

    /**
     * The order's channels by kind, null where there is none. The customers of its stops come
     * after the three every order has.
     *
     * @return array<string, ?ChatChannel>
     */
    public static function channels(Order $order): array
    {
        $channels = ChatChannel::where('company_uuid', $order->company_uuid)
            ->where(function ($query) use ($order) {
                $query->where('meta->order_public_id', $order->public_id)->orWhere('meta->' . self::STOREFRONT_ORDER, $order->uuid);
                if ($order->chat_channel_uuid) {
                    $query->orWhere('uuid', $order->chat_channel_uuid);
                }
            })
            ->oldest()
            ->get()
            // The one the order itself names comes before any other of its kind.
            ->sortByDesc(fn (ChatChannel $channel) => $channel->uuid === $order->chat_channel_uuid)
            ->groupBy(fn (ChatChannel $channel) => static::kindOf($channel));

        $kinds = static::kinds($order);

        return array_combine($kinds, array_map(fn (string $kind) => $channels->get($kind)?->first(), $kinds));
    }

    /**
     * The threads an order can have.
     *
     * @return array<int, string>
     */
    public static function kinds(Order $order): array
    {
        return [...self::KINDS, ...array_keys(static::stopCustomers($order))];
    }

    /**
     * The customers its stops are for, other than the order's own, by the kind of their thread.
     *
     * @return array<string, array{id: string, name: ?string, user: ?string}>
     */
    public static function stopCustomers(Order $order): array
    {
        if (!$order->payload_uuid) {
            return [];
        }

        $ids = Waypoint::where('payload_uuid', $order->payload_uuid)
            ->whereNotNull('customer_uuid')
            ->orderBy('order')
            ->pluck('customer_uuid')
            ->unique()
            ->reject(fn (string $id) => $id === $order->customer_uuid);
        if ($ids->isEmpty()) {
            return [];
        }

        $contacts = Contact::whereIn('uuid', $ids)->get()->keyBy('uuid');
        $vendors  = Vendor::whereIn('uuid', $ids->diff($contacts->keys()))->get()->keyBy('uuid');

        return $ids->filter(fn (string $id) => $contacts->has($id) || $vendors->has($id))
            ->mapWithKeys(fn (string $id) => [self::STOP_CUSTOMER . $id => [
                'id'   => $id,
                'name' => ($contacts->get($id) ?? $vendors->get($id))->name,
                'user' => data_get($contacts->get($id), 'user_uuid'),
            ]])
            ->all();
    }

    /** Who a thread's customer signs in as, if they do. */
    protected static function threadCustomer(Order $order, string $kind): ?string
    {
        return str_starts_with($kind, self::STOP_CUSTOMER) ? data_get(static::stopCustomers($order), [$kind, 'user']) : static::customerUser($order);
    }

    public static function find(Order $order, string $kind): ?ChatChannel
    {
        return static::channels($order)[$kind] ?? null;
    }

    /** A channel with no kind is from before there were any: the customer and the driver. */
    public static function kindOf(ChatChannel $channel): string
    {
        return match (data_get($channel->meta, 'kind')) {
            'customer'                => self::CUSTOMER,
            OrderChat::KIND_DISPATCH  => self::DISPATCH,
            self::STOP_CUSTOMER_MARK  => self::STOP_CUSTOMER . data_get($channel->meta, 'customer_uuid'),
            default                   => self::GROUP,
        };
    }

    public static function customerUser(Order $order): ?string
    {
        return data_get($order, 'customer.user_uuid');
    }

    public static function driverUser(Order $order): ?string
    {
        return data_get($order, 'driverAssigned.user_uuid');
    }

    public static function isClosed(Order $order, ?ChatChannel $channel): bool
    {
        return (bool) data_get($channel, 'meta.closed_at')
            || in_array($order->status, ['completed', 'canceled', 'expired'], true)
            || (bool) $order->config()?->isTerminalActivityCode((string) $order->status);
    }

    /**
     * Why nobody can write in a thread, or null when they can: `closed`, `no_customer`,
     * `customer_without_account` or `driver_not_assigned`.
     */
    public static function refusal(Order $order, string $kind, ?ChatChannel $channel): ?string
    {
        if (static::isClosed($order, $channel)) {
            return 'closed';
        }
        // A thread that is there has its people in it already.
        if ($kind === self::GROUP && $channel) {
            return null;
        }
        if (str_starts_with($kind, self::STOP_CUSTOMER)) {
            return static::threadCustomer($order, $kind) ? null : 'customer_without_account';
        }
        if ($kind !== self::CUSTOMER && !static::driverUser($order)) {
            return 'driver_not_assigned';
        }
        if ($kind !== self::DISPATCH && !static::customerUser($order)) {
            return $order->customer_uuid ? 'customer_without_account' : 'no_customer';
        }

        return null;
    }

    /**
     * The thread of a kind with the console user in it, started when needed. Only call it when
     * there is no `refusal()`.
     */
    public static function open(Order $order, string $kind, string $user): ChatChannel
    {
        if (str_starts_with($kind, self::STOP_CUSTOMER)) {
            // Never marked as the store's: Storefront would show it to the order's own customer.
            return static::openCustomer($order, $kind, $user);
        }

        $channel = match ($kind) {
            self::CUSTOMER => static::openCustomer($order, $kind, $user),
            self::DISPATCH => OrderChat::openDispatch($order, static::driverUser($order)),
            // Opening it puts the current driver in too; without both people, the one there is.
            default        => OrderChat::open($order) ?? static::find($order, self::GROUP),
        };
        // Not on the driver's thread: Storefront would tell the customer what is said there.
        $mark = $kind === self::DISPATCH ? [] : static::storefrontMark($order);
        if ($mark && !data_get($channel->meta, self::STOREFRONT_ORDER)) {
            $channel->meta = [...(array) $channel->meta, ...$mark];
            $channel->saveQuietly();
        }
        static::join($channel, $user, 'store');

        return $channel;
    }

    /** What Storefront puts on the channels of its own orders; nothing for any other order. */
    protected static function storefrontMark(Order $order): array
    {
        return $order->getMeta('storefront_id') ? [self::STOREFRONT_ORDER => $order->uuid, 'storefront_order_id' => $order->public_id] : [];
    }

    /** The thread between a customer and the organisation. Two messages at once must not make two. */
    protected static function openCustomer(Order $order, string $kind, string $user): ChatChannel
    {
        $stop = $kind === self::CUSTOMER ? null : static::stopCustomers($order)[$kind];
        $open = function () use ($order, $kind, $user, $stop) {
            $channel = static::find($order, $kind) ?? ChatChannel::create([
                'company_uuid'    => $order->company_uuid,
                'created_by_uuid' => $user,
                'name'            => 'Order ' . $order->public_id . ' · ' . ($stop['name'] ?? 'Customer'),
                'meta'            => [
                    'order_public_id' => $order->public_id,
                    'order_uuid'      => $order->uuid,
                    'kind'            => $stop ? self::STOP_CUSTOMER_MARK : self::CUSTOMER,
                    ...($stop ? ['customer_uuid' => $stop['id']] : []),
                ],
            ]);
            static::join($channel, $stop['user'] ?? static::customerUser($order), 'customer');
            static::join($channel, $user, 'store');

            return $channel;
        };

        try {
            return Cache::lock('fleetops:order-customer-chat:' . $order->uuid . ($stop ? ':' . $stop['id'] : ''), 15)->block(5, $open);
        } catch (LockTimeoutException $e) {
            return $open();
        }
    }

    /** Put a user in a channel, unless they are in it. */
    public static function join(ChatChannel $channel, string $user, string $role): ChatParticipant
    {
        $participant = ChatParticipant::firstOrCreate(
            ['chat_channel_uuid' => $channel->uuid, 'user_uuid' => $user],
            ['company_uuid' => $channel->company_uuid, 'meta' => ['role' => $role]]
        );
        // Whoever makes a channel is put in it without a role.
        if (!data_get($participant->meta, 'role')) {
            $participant->meta = [...(array) ($participant->meta ?? []), 'role' => $role];
            $participant->saveQuietly();
        }

        return $participant;
    }

    /** Write in a thread as a console user, and tell the others in it. */
    public static function send(Order $order, string $kind, string $user, string $content): ChatMessage
    {
        $channel = static::open($order, $kind, $user);
        $message = ChatMessage::create([
            'company_uuid'      => $channel->company_uuid,
            'chat_channel_uuid' => $channel->uuid,
            'sender_uuid'       => static::join($channel, $user, 'store')->uuid,
            'content'           => $content,
        ]);
        $message->notifyParticipants();

        return $message;
    }

    /**
     * Mark everything in a thread as read by a console user, who joins it: that is what counts
     * as read by the organisation.
     */
    public static function read(ChatChannel $channel, string $user): int
    {
        $reader = static::join($channel, $user, 'store');
        $unread = $channel->getUnreadMessagesForParticipant($reader);
        foreach ($unread as $message) {
            ChatReceipt::create(['company_uuid' => $channel->company_uuid, 'chat_message_uuid' => $message->uuid, 'participant_uuid' => $reader->uuid]);
        }

        return $unread->count();
    }

    /**
     * How many messages of the customer and the driver nobody from the organisation has read.
     * Whoever is looking has read what they sent themselves: an owner can be the driver too.
     */
    public static function unread(Order $order, ?ChatChannel $channel, ?string $viewer): int
    {
        if (!$channel) {
            return 0;
        }
        $people = array_values(array_diff(array_filter([static::threadCustomer($order, static::kindOf($channel)), static::driverUser($order)]), [$viewer]));
        if (!$people) {
            return 0;
        }

        $senders = ChatParticipant::where('chat_channel_uuid', $channel->uuid)->whereIn('user_uuid', $people)->pluck('uuid');

        return $senders->isEmpty() ? 0 : ChatMessage::where('chat_channel_uuid', $channel->uuid)
            ->whereIn('sender_uuid', $senders)
            ->whereDoesntHave('receipts', fn ($query) => $query->whereNotIn('participant_uuid', $senders))
            ->count();
    }

    /** A thread's latest messages, oldest first. */
    public static function messages(ChatChannel $channel, int $limit = self::PAGE_SIZE): Collection
    {
        return ChatMessage::where('chat_channel_uuid', $channel->uuid)
            ->with(['sender.user', 'attachments.file', 'receipts'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /** Who a participant is in the thread: what was recorded when they joined, else what they are on the order. */
    public static function roleOf(Order $order, ?ChatParticipant $participant): string
    {
        $recorded = data_get($participant, 'meta.role');
        $user     = data_get($participant, 'user_uuid');

        return match (true) {
            in_array($recorded, ['customer', 'driver', 'store', 'system'], true) => $recorded,
            $user && $user === static::customerUser($order)                      => 'customer',
            $user && $user === static::driverUser($order)                        => 'driver',
            default                                                              => 'store',
        };
    }

    public static function presentMessage(Order $order, ChatMessage $message, ?string $viewer): array
    {
        $sender = $message->sender;
        $user   = data_get($sender, 'user_uuid');
        $system = (bool) data_get($message, 'meta.system');

        return [
            'id'          => $message->public_id,
            'content'     => $message->content,
            'sender'      => [
                'id'   => data_get($sender, 'public_id'),
                'role' => $system ? 'system' : static::roleOf($order, $sender),
                'name' => data_get($sender, 'user.name'),
            ],
            'is_mine'     => $user !== null && $user === $viewer,
            'system'      => $system,
            'attachments' => $message->attachments->map(fn ($attachment) => [
                'id'   => data_get($attachment, 'file.public_id'),
                'url'  => data_get($attachment, 'file.url'),
                'name' => data_get($attachment, 'file.original_filename'),
                'type' => data_get($attachment, 'file.content_type'),
            ])->values()->all(),
            'read'        => $message->receipts->contains(fn ($receipt) => $receipt->participant_uuid !== $message->sender_uuid),
            'created_at'  => $message->created_at,
        ];
    }

    /** A thread with its messages, as Storefront's order chat answers it. */
    public static function present(Order $order, string $kind, ChatChannel $channel, ?string $viewer): array
    {
        $channel->load('participants.user');

        return [
            'id'           => $channel->public_id,
            'uuid'         => $channel->uuid,
            'channel'      => 'chat.' . $channel->public_id,
            'order'        => $order->public_id,
            'kind'         => $kind,
            'status'       => static::isClosed($order, $channel) ? 'closed' : 'open',
            'participants' => $channel->participants->map(fn ($participant) => [
                'id'        => $participant->public_id,
                'role'      => static::roleOf($order, $participant),
                'name'      => data_get($participant, 'user.name'),
                'is_online' => (bool) $participant->is_online,
            ])->values()->all(),
            'messages'     => static::messages($channel)->map(fn ($message) => static::presentMessage($order, $message, $viewer))->all(),
            'unread_count' => static::unread($order, $channel, $viewer),
        ];
    }
}
