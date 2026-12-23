<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Events\OrderTrackingOpened;
use Fleetbase\FleetOps\Exceptions\TrackingLinkRefusal;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\TrackingPage\TrackingRecipient;
use Fleetbase\FleetOps\Support\TrackingPage\TrackingResolver;
use Fleetbase\FleetOps\Support\TrackingPage\TrackingShare;
use Fleetbase\FleetOps\Support\TrackingPage\TrackingView;
use Fleetbase\Models\Company;
use Fleetbase\Services\SmsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The live tracking link a driver shares with the order's customer from Navigator, and what
 * became of it: when it was sent (by the driver, or on its own when the order started) and
 * when the customer opened it.
 *
 * The link is the order's tracking page with a share token for the order's customer, so it
 * opens their live view without a code. The token's expiry is kept per order, so the same
 * link is handed out each time; it is renewed only when fewer than 12 hours are left, and a
 * fresh one lasts 36 hours, so a link sent at the start still opens at the last waypoint.
 *
 * History and views are kept in the cache for 7 days per order (no table): they are about
 * a delivery in progress, and the order's own record stays the source of truth.
 */
class TrackingLinks
{
    public const CHANNEL_SMS      = 'sms';
    public const CHANNEL_EMAIL    = 'email';
    public const CHANNEL_TEXT     = 'text';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_SHARE    = 'share';

    /** Channels the server sends itself; the rest are the driver sharing from their own phone. */
    public const SERVER_CHANNELS = [self::CHANNEL_SMS, self::CHANNEL_EMAIL];

    public const CHANNELS = [self::CHANNEL_SMS, self::CHANNEL_EMAIL, self::CHANNEL_TEXT, self::CHANNEL_WHATSAPP, self::CHANNEL_SHARE];

    public const BY_DRIVER = 'driver';
    public const BY_AUTO   = 'auto';

    public const LINK_HOURS       = 36;
    public const RENEW_BELOW      = 12;
    public const TTL_DAYS         = 7;
    public const WATCHING_SECONDS = 60;
    public const SEND_INTERVAL    = 60;
    public const HISTORY_LIMIT    = 50;

    protected const PREFIX = 'fleetops:tracking-link:';

    /**
     * Everything the app shows on the Share live tracking sheet.
     */
    public static function payload(Order $order): array
    {
        $order->loadMissing(['trackingNumber']);
        [$url, $expiresAt] = static::link($order);
        $recipient         = static::recipient($order);
        $views             = static::views($order);
        $lastViewed        = $views['last_viewed_at'] ?? null;

        return [
            'url'            => $url,
            'expires_at'     => $expiresAt,
            'message'        => static::message($order, $url),
            'customer'       => [
                'first_name' => static::firstName(data_get($recipient?->customer, 'name')),
                'can_sms'    => (bool) ($recipient?->phone && static::smsAvailable()),
                'can_email'  => (bool) $recipient?->email,
            ],
            'auto_send'      => NavigatorSettings::autoSendsTrackingLink($order->company_uuid),
            'opened_at'      => $views['opened_at'] ?? null,
            'last_viewed_at' => $lastViewed,
            'watching'       => $lastViewed ? Carbon::parse($lastViewed)->gt(now()->subSeconds(static::WATCHING_SECONDS)) : false,
            'history'        => static::history($order),
        ];
    }

    /**
     * The link and when its token expires: the tracking page for the order's number, with a
     * share token for the order's customer; the plain page when the order has no customer.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function link(Order $order): array
    {
        $number = data_get($order, 'trackingNumber.tracking_number');
        $page   = TrackingCode::pageUrl($number, $order->company_uuid);
        $scope  = TrackingScope::forOrder($order);
        if (!$scope || !$number) {
            return [$page, null];
        }

        $expiresAt = static::expiry($order);
        $token     = TrackingShare::token($scope->order_uuid, $scope->customer_uuid, $expiresAt);

        return [$page . (str_contains($page, '?') ? '&' : '?') . 'share=' . $token, $expiresAt->toISOString()];
    }

    /**
     * "Jamie from Purbeck Couriers is on the way. Follow your delivery live: {url}".
     */
    public static function message(Order $order, string $url): string
    {
        $driver = static::driverOf($order);
        $first  = static::firstName(data_get($driver, 'name'));
        $org    = static::organizationName($order);

        if ($first && $org) {
            return $first . ' from ' . $org . ' is on the way. Follow your delivery live: ' . $url;
        }
        if ($first) {
            return $first . ' is on the way with your delivery. Follow it live: ' . $url;
        }
        if ($org) {
            return 'Your delivery from ' . $org . ' is on the way. Follow it live: ' . $url;
        }

        return 'Your delivery is on the way. Follow it live: ' . $url;
    }

    /**
     * Send the link to the customer (sms, email) or record that the driver shared it from
     * their own phone (text, whatsapp, share).
     *
     * @throws TrackingLinkRefusal when it cannot go out on that channel
     */
    public static function send(Order $order, string $channel, string $by = self::BY_DRIVER): void
    {
        if (!in_array($channel, static::CHANNELS, true)) {
            throw new TrackingLinkRefusal('channel must be one of ' . implode(', ', static::CHANNELS) . '.', 422);
        }

        if (!in_array($channel, static::SERVER_CHANNELS, true)) {
            static::record($order, 'sent', $channel, $by);

            return;
        }

        $order->loadMissing(['trackingNumber']);
        $recipient = static::recipient($order);
        if (!$recipient) {
            throw new TrackingLinkRefusal('This order has no customer to send the link to.', 422);
        }

        if ($channel === self::CHANNEL_SMS) {
            if (!static::smsAvailable()) {
                throw new TrackingLinkRefusal('Text messages are not set up for this organization. Send the link from your phone instead.', 422);
            }
            if (!$recipient->phone) {
                throw new TrackingLinkRefusal('The customer has no phone number to text. Send the link another way.', 422);
            }
        }
        if ($channel === self::CHANNEL_EMAIL && !$recipient->email) {
            throw new TrackingLinkRefusal('The customer has no email address. Send the link another way.', 422);
        }

        if (!Cache::add(static::key($order, 'send-lock'), 1, static::SEND_INTERVAL)) {
            throw new TrackingLinkRefusal('The link was just sent. Try again in a minute.', 429);
        }

        [$url]   = static::link($order);
        $message = static::message($order, $url);

        try {
            if ($channel === self::CHANNEL_SMS) {
                static::sendSms($order, $recipient->phone, $message);
            } else {
                $org = static::organizationName($order);
                static::sendEmail($recipient->email, $org ? 'Your delivery from ' . $org . ' is on the way' : 'Your delivery is on the way', $message);
            }
        } catch (\Throwable $e) {
            Cache::forget(static::key($order, 'send-lock'));
            Log::warning('Could not send the live tracking link', ['order' => $order->public_id, 'channel' => $channel, 'error' => $e->getMessage()]);

            throw new TrackingLinkRefusal('The link could not be sent just now. Try again, or send it from your phone.', 422);
        }

        static::record($order, 'sent', $channel, $by);
    }

    /**
     * Send the link once per order when it starts, if the organization asked for it: by text
     * when it can, else by email. Never throws: an order start must not fail over it.
     */
    public static function autoSend(Order $order): void
    {
        try {
            if (!NavigatorSettings::autoSendsTrackingLink($order->company_uuid)) {
                return;
            }
            if (!Cache::add(static::key($order, 'auto'), now()->toISOString(), now()->addDays(static::TTL_DAYS))) {
                return;
            }

            $order->loadMissing(['trackingNumber']);
            $recipient = static::recipient($order);
            $channel   = match (true) {
                $recipient && $recipient->phone && static::smsAvailable()  => self::CHANNEL_SMS,
                $recipient && (bool) $recipient->email                     => self::CHANNEL_EMAIL,
                default                                                    => null,
            };
            if ($channel === null) {
                return;
            }

            static::send($order, $channel, self::BY_AUTO);
        } catch (\Throwable $e) {
            Log::warning('Could not send the live tracking link when the order started', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The customer looked at the tracking page: remember when first and last, and tell the
     * driver the first time.
     */
    public static function recordView(Order $order): void
    {
        try {
            $now   = now()->toISOString();
            $ttl   = now()->addDays(static::TTL_DAYS);
            $first = Cache::add(static::key($order, 'opened'), $now, $ttl);
            $views = static::views($order);

            $views['opened_at']      = $views['opened_at'] ?? Cache::get(static::key($order, 'opened'), $now);
            $views['last_viewed_at'] = $now;
            Cache::put(static::key($order, 'views'), $views, $ttl);

            if ($first) {
                static::record($order, 'opened', null, null, $now);
                static::announceOpened($order, $views['opened_at']);
            }
        } catch (\Throwable $e) {
            // A view not recorded only leaves the driver's sheet less informed.
        }
    }

    public static function record(Order $order, string $type, ?string $channel, ?string $by, ?string $at = null): void
    {
        $history = static::history($order);
        array_unshift($history, ['type' => $type, 'at' => $at ?? now()->toISOString(), 'channel' => $channel, 'by' => $by]);
        Cache::put(static::key($order, 'history'), array_slice($history, 0, static::HISTORY_LIMIT), now()->addDays(static::TTL_DAYS));
    }

    /** Newest first. */
    public static function history(Order $order): array
    {
        $history = Cache::get(static::key($order, 'history'), []);

        return is_array($history) ? array_values($history) : [];
    }

    public static function views(Order $order): array
    {
        $views = Cache::get(static::key($order, 'views'), []);

        return is_array($views) ? $views : [];
    }

    /** The order's display name for the customer: the tracking page's brand, else the company's name. Never the platform's. */
    public static function organizationName(Order $order): ?string
    {
        $company = $order->company_uuid ? Company::where('uuid', $order->company_uuid)->first() : null;
        $name    = null;

        try {
            $config = (new TrackingResolver())->config($order->company_uuid);
            $name   = (new TrackingView())->branding($config, $company)['name'] ?? null;
        } catch (\Throwable $e) {
            $name = null;
        }

        foreach ([$name, data_get($company, 'name')] as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate !== '' && strcasecmp($candidate, 'Fleetbase') !== 0) {
                return $candidate;
            }
        }

        return null;
    }

    protected static function expiry(Order $order): Carbon
    {
        $key    = static::key($order, 'expires');
        $stored = Cache::get($key);
        if (is_numeric($stored)) {
            $expires = Carbon::createFromTimestamp((int) $stored);
            if ($expires->gt(now()->addHours(static::RENEW_BELOW))) {
                return $expires;
            }
        }

        $expires = now()->addHours(static::LINK_HOURS)->startOfMinute();
        Cache::put($key, $expires->getTimestamp(), $expires->copy()->addHour());

        return $expires;
    }

    protected static function recipient(Order $order): ?TrackingRecipient
    {
        $scope = TrackingScope::forOrder($order);
        if (!$scope) {
            return null;
        }

        $recipient = TrackingRecipient::for($scope, data_get($order, 'payload.dropoff.phone'));

        return $recipient->customer ? $recipient : null;
    }

    protected static function driverOf(Order $order): ?Driver
    {
        return $order->driver_assigned_uuid ? Driver::where('uuid', $order->driver_assigned_uuid)->first() : null;
    }

    protected static function announceOpened(Order $order, string $openedAt): void
    {
        $driver = static::driverOf($order);
        if (!$driver) {
            return;
        }

        try {
            event(new OrderTrackingOpened((string) $order->public_id, $openedAt, $driver->public_id, (string) $driver->uuid));
        } catch (\Throwable $e) {
            Log::debug('Could not announce that the tracking link was opened', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    protected static function firstName(mixed $name): ?string
    {
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            return null;
        }

        return preg_split('/\s+/', $name)[0] ?: null;
    }

    protected static function key(Order $order, string $what): string
    {
        return static::PREFIX . $order->uuid . ':' . $what;
    }

    /**
     * Whether the instance can send SMS, as the tracking page decides it: Twilio only with
     * credentials, other providers by their own configuration.
     */
    public static function smsAvailable(): bool
    {
        if (filled(config('services.twilio.sid')) && filled(config('services.twilio.token'))) {
            return true;
        }

        try {
            return collect((new SmsService())->getAvailableProviders())
                ->except(SmsService::PROVIDER_TWILIO)
                ->contains(fn ($provider) => (bool) data_get($provider, 'available'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function sendSms(Order $order, string $phone, string $message): void
    {
        $company = $order->company_uuid ? Company::where('uuid', $order->company_uuid)->first() : null;
        $options = [];
        if (data_get($company, 'options.alpha_numeric_sender_id_enabled') && data_get($company, 'options.alpha_numeric_sender_id')) {
            $options['twilioParams'] = ['from' => data_get($company, 'options.alpha_numeric_sender_id')];
        }

        app(SmsService::class)->send($phone, $message, $options);
    }

    protected static function sendEmail(string $email, string $subject, string $message): void
    {
        Mail::raw($message, fn ($mail) => $mail->to($email)->subject($subject));
    }
}
