<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\FleetOps\Exceptions\OrderEditLockedException;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\IntegratedVendor;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Saves an edited order in one go: its own fields, route, items, custom fields and Service
 * Quote, all of them or none. The input holds only what was changed:
 *
 *     order                {internal_id, notes, scheduled_at, customer_uuid, driver_assigned_uuid, ...}
 *     route                {pickup, dropoff, return, waypoints}, the whole route
 *     entities             the whole list of items; one going to a new address names it by `_import_id`
 *     custom_field_values  [{custom_field_uuid, value, value_type}]
 *     service_quote_uuid   the Service Quote that takes the place of the one there is
 *
 * What may be changed at the order's status is OrderEditPolicy's; the order type besides, which
 * stays once the order is dispatched. A finished order keeps everything but its metadata.
 */
class OrderEditor
{
    /** Saved as they come. The others are looked up first. */
    protected const PLAIN_FIELDS = [
        'internal_id',
        'notes',
        'scheduled_at',
        'time_window_start',
        'time_window_end',
        'required_skills',
        'required_vehicle_type',
        'orchestrator_priority',
        'pod_required',
        'pod_method',
        'adhoc',
        'adhoc_distance',
        'adhoc_strategy',
        'meta',
    ];

    protected const WINDOW_FIELDS = ['time_window_start', 'time_window_end'];

    public function __construct(protected Order $order)
    {
    }

    public static function for(Order $order): self
    {
        return new static($order);
    }

    /**
     * What the order's status leaves open to change, for the form.
     */
    public function rules(): array
    {
        return [...OrderEditPolicy::for($this->order)->toArray(), 'type_locked' => $this->typeLocked()];
    }

    /**
     * Why the order type stays, or null when it can still be changed: the steps an order goes
     * through are its type's, so one that has taken a step keeps it.
     */
    public function typeLocked(): ?string
    {
        $policy = OrderEditPolicy::for($this->order);
        if ($policy->stage() === OrderEditPolicy::STAGE_TERMINAL) {
            return $policy->locked()[OrderEditPolicy::FIELD_NOTES];
        }

        if ($this->order->dispatched || $policy->stage() !== OrderEditPolicy::STAGE_OPEN) {
            return 'The order type cannot be changed once the order is dispatched.';
        }

        return $policy->status() === static::firstStatusOf($this->currentConfig()) || $policy->status() === 'created'
            ? null
            : 'The order type cannot be changed once the order is being worked on.';
    }

    /**
     * @return string[] the changes announced
     *
     * @throws OrderEditLockedException            the order's status locks something in it
     * @throws FleetbaseRequestValidationException something in it is not there or not theirs
     */
    public function save(array $input): array
    {
        $order    = $this->order;
        $fields   = Arr::get($input, 'order');
        $fields   = is_array($fields) ? $fields : [];
        $route    = Arr::get($input, 'route');
        $route    = is_array($route) ? $route : null;
        $entities = Arr::get($input, 'entities');
        $entities = is_array($entities) ? $entities : null;
        $values   = Arr::get($input, 'custom_field_values');
        $values   = is_array($values) ? $values : [];
        $quoteId  = Arr::get($input, 'service_quote_uuid');

        $edit = OrderEdit::begin($order);
        $this->guard($edit, $fields, $route, $entities, $values || $quoteId);

        $attributes = $this->attributes($fields);
        $quote      = $quoteId ? $this->quote($quoteId) : null;
        $refusal    = $route && $order->payload instanceof Payload ? $order->payload->doneStopsRefusal(static::stopsOf($route)) : null;
        if ($refusal) {
            throw new FleetbaseRequestValidationException(['route' => $refusal]);
        }

        $driverBefore = $order->driver_assigned_uuid;
        $stopsBefore  = $this->stopDetails();

        DB::transaction(function () use ($order, $attributes, $route, $entities, $values, $quote) {
            $payload = $order->payload;

            if ($payload instanceof Payload) {
                if ($route) {
                    static::applyRoute($payload, $route);
                }
                if ($entities !== null) {
                    $payload->syncEntities($this->withDestinations($payload, $entities, $route ?? []));
                }
                if (isset($attributes['type'])) {
                    $payload->update(['type' => $attributes['type']]);
                }
            }

            if ($attributes) {
                $order->fill($attributes);
                if ($order->isDirty()) {
                    $order->save();
                }
            }

            if ($values) {
                $order->syncCustomFieldValues($values);
            }

            if ($quote) {
                $order->purchaseServiceQuote($quote);
            }
        });

        if ($this->stopDetails() !== $stopsBefore) {
            $edit->markChanged(OrderEditPolicy::FIELD_WAYPOINTS);
        }

        // A driver given the order just now has all of it already.
        return $edit->commit([], $driverBefore === $order->driver_assigned_uuid);
    }

    /**
     * Puts a route on the order: the ends named in it are set, or taken off when empty. Without
     * `waypoints` it is a pickup and a drop-off, so its stops go.
     */
    public static function applyRoute(Payload $payload, array $route): void
    {
        $places = [$payload->pickup_uuid, $payload->dropoff_uuid];

        foreach (['pickup' => 'setPickup', 'dropoff' => 'setDropoff', 'return' => 'setReturn'] as $end => $set) {
            if (!array_key_exists($end, $route)) {
                continue;
            }
            if ($route[$end]) {
                $payload->{$set}($route[$end], ['save' => true]);
            } else {
                $payload->removePlace($end, ['save' => true]);
            }
        }

        if (!empty($route['waypoints']) && is_array($route['waypoints'])) {
            $payload->updateWaypoints($route['waypoints']);
        } elseif ($route) {
            $payload->removeWaypoints();
        }

        // An address given another place takes its items with it (a stop's follow in updateWaypoints).
        $payload->moveEntities($places[0], $payload->pickup_uuid);
        $payload->moveEntities($places[1], $payload->dropoff_uuid);
    }

    /**
     * Refuses what the order's status locks, all of it at once.
     */
    protected function guard(OrderEdit $edit, array $fields, ?array $route, ?array $entities, bool $hasMore): void
    {
        $policy  = $edit->policy();
        $refused = [];

        if ($policy->stage() === OrderEditPolicy::STAGE_TERMINAL) {
            $others = array_diff(array_keys($fields), ['meta']);
            if ($others || $route || $entities !== null || $hasMore) {
                throw new OrderEditLockedException($policy->locked());
            }

            return;
        }

        if (array_key_exists('order_config_uuid', $fields) && ($reason = $this->typeLocked())) {
            $refused['type'] = $reason;
        }

        if (array_intersect(self::WINDOW_FIELDS, array_keys($fields)) && !$policy->allows(OrderEditPolicy::FIELD_SCHEDULE)) {
            $refused[OrderEditPolicy::FIELD_SCHEDULE] = $policy->locked()[OrderEditPolicy::FIELD_SCHEDULE];
        }

        $asked = Arr::only($fields, ['scheduled_at', 'notes']);
        if ($route) {
            $asked += array_fill_keys(array_intersect(OrderEditPolicy::ROUTE_FIELDS, array_keys($route)), true);
        }
        if ($entities !== null) {
            $asked['entities'] = $entities;
        }
        if (!empty($fields['customer_uuid'])) {
            $asked['customer'] = $fields['customer_uuid'];
        }

        foreach ($edit->requestedChanges($asked, OrderEdit::ENTITIES_REPLACE) as $field => $context) {
            if ($reason = $policy->check($field, is_array($context) ? $context : [])) {
                $refused[$field] = $reason;
            }
        }

        if ($refused) {
            throw new OrderEditLockedException($refused);
        }
    }

    /**
     * The order's own columns from the fields sent.
     */
    protected function attributes(array $fields): array
    {
        $errors     = [];
        $attributes = Arr::only($fields, self::PLAIN_FIELDS);
        $has        = fn (string $key) => array_key_exists($key, $fields);

        if ($has('orchestrator_priority')) {
            // Never null: the column has a default, which an explicit null goes past.
            $priority                            = $fields['orchestrator_priority'];
            $attributes['orchestrator_priority'] = is_numeric($priority) ? max(0, min(100, (int) $priority)) : 50;
        }

        if ($has('adhoc_strategy') && $fields['adhoc_strategy'] && !in_array($fields['adhoc_strategy'], AdhocDispatch::names(), true)) {
            $errors['adhoc_strategy'] = 'Choose another way to offer the order.';
        }

        $asksProof = $has('pod_required') ? $fields['pod_required'] : $this->order->pod_required;
        $method    = $has('pod_method') ? $fields['pod_method'] : $this->order->pod_method;
        if (($has('pod_required') || $has('pod_method')) && $asksProof && !$method) {
            $errors['pod_method'] = 'A proof of delivery method is required.';
        }

        if ($has('order_config_uuid')) {
            $config = OrderConfig::where('uuid', $fields['order_config_uuid'])->where('company_uuid', $this->order->company_uuid)->first();
            if ($config instanceof OrderConfig) {
                $attributes += ['order_config_uuid' => $config->uuid, 'type' => $config->key, 'status' => static::firstStatusOf($config)];
                if (!$config->allowsDispatch()) {
                    $attributes['adhoc'] = false;
                }
            } else {
                $errors['order_config_uuid'] = 'Choose an order type.';
            }
        }

        $parties = [
            'customer'    => [[Contact::class, Vendor::class], 'This customer isn\'t in your organization. Choose another one.'],
            'facilitator' => [[Vendor::class, Contact::class, IntegratedVendor::class], 'This facilitator isn\'t in your organization. Choose another one.'],
        ];
        foreach ($parties as $key => [$models, $message]) {
            if (!$has($key . '_uuid')) {
                continue;
            }
            $party = $this->findOwn($models, $fields[$key . '_uuid']);
            if ($fields[$key . '_uuid'] && !$party) {
                $errors[$key . '_uuid'] = $message;
                continue;
            }
            $attributes[$key . '_uuid'] = $party?->uuid;
            $attributes[$key . '_type'] = $party ? get_class($party) : null;
        }

        $assignments = [
            'driver_assigned_uuid'  => [Driver::class, 'The selected driver isn\'t in your organization. Choose one of your own drivers.'],
            'vehicle_assigned_uuid' => [Vehicle::class, 'The selected vehicle isn\'t in your organization. Choose one of your own vehicles.'],
        ];
        foreach ($assignments as $key => [$model, $message]) {
            if (!$has($key)) {
                continue;
            }
            if ($fields[$key] && !$this->findOwn([$model], $fields[$key])) {
                $errors[$key] = $message;
                continue;
            }
            $attributes[$key] = $fields[$key] ?: null;
        }

        if ($errors) {
            throw new FleetbaseRequestValidationException($errors);
        }

        return $attributes;
    }

    /**
     * Items going to an address that had no id when they were sent, now that it has one.
     */
    protected function withDestinations(Payload $payload, array $entities, array $route): array
    {
        $named = [];
        foreach (['pickup', 'dropoff'] as $end) {
            if ($importId = data_get($route, $end . '._import_id')) {
                $named[$importId] = $payload->getAttribute($end . '_uuid');
            }
        }

        $placeAt = $payload->waypointMarkers()->pluck('place_uuid', 'order');
        foreach (static::stopsOf($route) as $index => $stop) {
            if ($importId = data_get($stop, 'place._import_id')) {
                $named[$importId] = $placeAt[$index] ?? null;
            }
        }

        return array_map(function ($entity) use ($named) {
            $importId = is_array($entity) ? ($entity['_import_id'] ?? null) : null;

            return $importId && isset($named[$importId]) ? [...Arr::except($entity, '_import_id'), 'destination_uuid' => $named[$importId]] : $entity;
        }, $entities);
    }

    /**
     * What the driver is told at each stop. Its place and turn are OrderEdit's to compare.
     */
    protected function stopDetails(): array
    {
        return Waypoint::where('payload_uuid', $this->order->payload_uuid)
            ->orderBy('uuid')
            ->get()
            ->mapWithKeys(fn (Waypoint $stop) => [$stop->uuid => json_encode(Arr::only($stop->getAttributes(), ['type', 'time_window_start', 'time_window_end', 'service_time', 'notes', 'pod_method', 'pod_required']))])
            ->all();
    }

    protected static function stopsOf(array $route): array
    {
        return is_array($route['waypoints'] ?? null) ? array_values($route['waypoints']) : [];
    }

    protected function quote(mixed $id): ServiceQuote
    {
        $quote = is_string($id) ? ServiceQuote::where('uuid', $id)->where('company_uuid', $this->order->company_uuid)->first() : null;
        if (!$quote instanceof ServiceQuote) {
            throw new FleetbaseRequestValidationException(['service_quote_uuid' => 'This Service Quote is no longer there. Get a new one.']);
        }

        return $quote;
    }

    protected function findOwn(array $models, mixed $uuid): mixed
    {
        if (!is_string($uuid) || $uuid === '') {
            return null;
        }

        foreach ($models as $model) {
            if ($found = $model::where('uuid', $uuid)->where('company_uuid', $this->order->company_uuid)->first()) {
                return $found;
            }
        }

        return null;
    }

    protected function currentConfig(): ?OrderConfig
    {
        $config = $this->order->order_config_uuid ? OrderConfig::where('uuid', $this->order->order_config_uuid)->first() : null;

        return $config instanceof OrderConfig ? $config : null;
    }

    protected static function firstStatusOf(?OrderConfig $config): string
    {
        return $config && $config->hasConfiguredLifecycle() ? (string) $config->getInitialStatusCode() : 'created';
    }
}
