<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderThreads;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An order's chats in the console: with its customer, with its driver, and with both, and with
 * each other customer its stops are for. Answers as
 * Storefront's order chat does, for the same channels; see OrderThreads.
 *
 * fleet-ops/int/v1/orders/{id}/chat
 */
class OrderChatController extends Controller
{
    use AuthorizesMethods;

    public const MAX_LENGTH = 2000;

    public function __construct()
    {
        $this->authorizeMethods([
            'summary' => 'view order',
            'show'    => 'view order',
            'read'    => 'view order',
            'send'    => ['update order', 'dispatch order'],
        ]);
    }

    /** Which threads the order has, what is unread in each and the last message. */
    public function summary(string $id): JsonResponse
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return $this->notFound();
        }

        $viewer   = session('user');
        $channels = OrderThreads::channels($order);
        $unread   = array_map(fn ($channel) => OrderThreads::unread($order, $channel, $viewer), $channels);
        $last     = array_map(function ($channel) use ($order, $viewer) {
            $message = $channel ? OrderThreads::messages($channel, 1)->first() : null;

            return $message ? OrderThreads::presentMessage($order, $message, $viewer) : null;
        }, $channels);

        $customers = [];
        foreach (OrderThreads::stopCustomers($order) as $kind => $customer) {
            $customers[] = ['kind' => $kind, 'id' => $customer['id'], 'name' => $customer['name']];
        }

        return response()->json([
            'unread'        => $unread,
            'unread_total'  => array_sum($unread),
            'threads'       => array_map(fn ($channel) => $channel !== null, $channels),
            // Core broadcasts a thread's messages on `chat.{uuid}`, which the order window listens on.
            'channels'      => array_map(fn ($channel) => $channel ? ['uuid' => $channel->uuid, 'public_id' => $channel->public_id] : null, $channels),
            'last_messages' => $last,
            // Only when stops are for other customers than the order's: each has a thread of its own.
            ...($customers ? ['customers' => $customers] : []),
        ]);
    }

    public function show(string $id, string $kind): JsonResponse
    {
        $order = $this->findOrder($id);
        if (!$order || !in_array($kind, OrderThreads::kinds($order), true)) {
            return $this->notFound();
        }

        // Looking does not start a thread; the first message does.
        $channel = OrderThreads::find($order, $kind);
        $refusal = OrderThreads::refusal($order, $kind, $channel);

        return response()->json([
            'chat'      => $channel ? OrderThreads::present($order, $kind, $channel, session('user')) : null,
            'reason'    => $refusal ?? ($channel ? null : 'not_started'),
            'can_write' => $refusal === null,
        ]);
    }

    /** Write in a thread as the signed-in user. */
    public function send(Request $request, string $id, string $kind): JsonResponse
    {
        $content = trim((string) $request->input('content'));
        if ($content === '' || mb_strlen($content) > static::MAX_LENGTH) {
            return response()->error($content === '' ? 'Write a message first.' : 'A message can be at most ' . static::MAX_LENGTH . ' characters.', 422);
        }

        $order = $this->findOrder($id);
        $user  = session('user');
        if (!$order || !$user || !in_array($kind, OrderThreads::kinds($order), true)) {
            return $this->notFound();
        }

        $refusal = OrderThreads::refusal($order, $kind, OrderThreads::find($order, $kind));
        if ($refusal) {
            return response()->error(match ($refusal) {
                'closed'              => 'This chat closed when the order finished.',
                'driver_not_assigned' => 'Assign a driver to message them.',
                default               => 'This order\'s customer has no account to message.',
            }, $refusal === 'closed' ? 423 : 409);
        }

        $message = OrderThreads::send($order, $kind, $user, $content);
        $message->load(['sender.user', 'attachments.file', 'receipts']);

        return response()->json(['message' => OrderThreads::presentMessage($order, $message, $user)]);
    }

    public function read(string $id, string $kind): JsonResponse
    {
        $order   = $this->findOrder($id);
        $channel = $order ? OrderThreads::find($order, $kind) : null;

        return response()->json(['read' => $channel && session('user') ? OrderThreads::read($channel, session('user')) : 0]);
    }

    /** One of the signed-in organisation's orders. */
    protected function findOrder(string $id): ?Order
    {
        $company = session('company');
        if (!$company) {
            return null;
        }

        try {
            return Order::findRecordOrFail($id, ['customer', 'driverAssigned', 'orderConfig'], ['*'], fn ($query) => $query->where('company_uuid', $company));
        } catch (ModelNotFoundException $e) {
            return null;
        }
    }

    protected function notFound(): JsonResponse
    {
        return response()->error('Order not found.', 404);
    }
}
