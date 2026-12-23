<?php

namespace Fleetbase\FleetOps\Http\Resources\v1;

use Fleetbase\FleetOps\Http\Resources\v1\Compact\Vehicle as CompactVehicle;
use Fleetbase\FleetOps\Support\CompactRequest;
use Fleetbase\FleetOps\Support\ProfileAccountManager;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\Http\Resources\FleetbaseResourceCollection;
use Fleetbase\Http\Resources\User;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Support\Http;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class Driver extends FleetbaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function toArray($request)
    {
        $compact = CompactRequest::wants($request);

        return $this->withCustomFields([
            'id'                            => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'uuid'                          => $this->when(Http::isInternalRequest(), $this->uuid),
            'user_uuid'                     => $this->when(Http::isInternalRequest(), $this->user_uuid),
            'company_uuid'                  => $this->when(Http::isInternalRequest(), $this->company_uuid),
            'vehicle_uuid'                  => $this->when(Http::isInternalRequest(), $this->vehicle_uuid),
            'vendor_uuid'                   => $this->when(Http::isInternalRequest(), $this->vendor_uuid),
            'current_job_uuid'              => $this->when(Http::isInternalRequest(), $this->current_job_uuid),
            'public_id'                     => $this->when(Http::isInternalRequest(), $this->public_id),
            // A compact driver has no user object: a user without its role and permissions must not reach
            // the console's store, where IAM could open and save it. Its name, email and phone are below.
            'user'                          => $this->when(!$compact, fn () => Http::isPublicRequest() ? $this->user?->public_id : new User($this->user)),
            'internal_id'                   => $this->internal_id,
            'is_staff_linked'               => $this->when(Http::isInternalRequest(), fn () => ProfileAccountManager::isStaffAccount($this->user)),
            'login_status'                  => $this->when(Http::isInternalRequest(), fn () => data_get($this, 'user.status')),
            'company'                       => $this->when(Http::isPublicRequest(), fn () => $this->company ? $this->company->public_id : null),
            'company_name'                  => $this->when(Http::isPublicRequest(), fn () => $this->company ? $this->company->name : null),
            'name'                          => $this->name,
            'email'                         => $this->email,
            'phone'                         => $this->phone,
            'timezone'                      => data_get($this, 'user.timezone'),
            'drivers_license_number'        => $this->drivers_license_number,
            'license_expiry'                => $this->formatDateOnly($this->license_expiry),
            'photo_url'                     => $this->photo_url,
            'avatar_url'                    => $this->avatar_url,
            'avatar_value'                  => $this->when(Http::isInternalRequest(), fn () => $this->avatarValue()),
            'vehicle_name'                  => $this->when(Http::isInternalRequest(), $this->vehicle_name),
            'vehicle_avatar'                => $this->vehicle_avatar,
            'vendor_name'                   => $this->when(Http::isInternalRequest(), $this->vendor_name),
            'assigned_orders_count'         => $this->when(Http::isInternalRequest(), fn () => $this->assignedOrdersCount()),
            'current_order_reference'       => $this->when(Http::isInternalRequest(), fn () => $this->currentOrderReference()),
            'vehicle'                       => $this->whenLoaded('vehicle', fn () => $compact ? ($this->vehicle ? new CompactVehicle($this->vehicle) : null) : new VehicleWithoutDriver($this->vehicle)),
            'current_job'                   => $this->whenLoaded('currentJob', fn () => new Order($this->currentJob)),
            'current_job_id'                => $this->when(Http::isInternalRequest(), $this->currentJobTracking()),
            'jobs'                          => $this->whenLoaded('jobs', fn () => $this->getJobs()),
            'vendor'                        => $this->whenLoaded('vendor', fn () => new Vendor($this->vendor)),
            // Public callers receive each assignment as a public id so a write
            // can be read back; the nested objects above are unchanged.
            'vehicle_id'                    => $this->when(Http::isPublicRequest(), fn () => $this->vehicle_id),
            'vendor_id'                     => $this->when(Http::isPublicRequest(), fn () => $this->vendor_id),
            'job_id'                        => $this->when(Http::isPublicRequest(), fn () => data_get($this, 'currentJob.public_id')),
            'fleets'                        => $this->whenLoaded('fleets', fn () => Fleet::collection($this->fleets()->without('drivers')->get())),
            'current_shift'                 => $this->whenLoaded('currentShift', fn () => $this->currentShift),
            'location'                      => $this->wasRecentlyCreated ? new Point(0, 0) : Utils::castPoint($this->location),
            'heading'                       => (int) data_get($this, 'heading', 0),
            'bearing'                       => data_get($this, 'bearing'),
            'altitude'                      => (int) data_get($this, 'altitude', 0),
            'speed'                         => (int) data_get($this, 'speed', 0),
            'country'                       => data_get($this, 'country'),
            'currency'                      => $this->currencyCode(),
            'city'                          => data_get($this, 'city', Utils::getCapitalCityFromCountryCode($this->country)),
            'online'                        => data_get($this, 'online', false),
            // Only where the query asked for it (the live map): when the last position was recorded.
            'last_position_at'              => $this->when(isset($this->resource->last_position_at), fn () => Carbon::parse($this->resource->last_position_at)->toIso8601String()),
            // When the driver went on duty; null while off duty.
            'online_since'                  => $this->online_since,
            // When the driver started the break they are on; null when not on one.
            'break_started_at'              => $this->break_started_at,
            'current_status'                => data_get($this, 'current_status'),
            'status'                        => $this->status,
            // Only for a driver still waiting on the documents their organization asks for.
            'documents'                     => $this->when($this->status === 'pending', fn () => \Fleetbase\FleetOps\Support\DriverDocuments::summary($this->resource)),
            'token'                         => $this->token,
            // Orchestrator constraints
            'skills'                        => data_get($this, 'skills'),
            'max_travel_time'               => $this->max_travel_time,
            'max_distance'                  => $this->max_distance,
            'time_window_start'             => $this->time_window_start,
            'time_window_end'               => $this->time_window_end,
            'meta'                          => data_get($this, 'meta', Utils::createObject()),
            'updated_at'                    => $this->updated_at,
            'created_at'                    => $this->created_at,
        ]);
    }

    /**
     * The avatar as stored, which for a driver in a vehicle is the vehicle's: reading the
     * original goes through the model's accessor, and that looks the vehicle up again.
     */
    protected function avatarValue(): ?string
    {
        if ($this->resource->relationLoaded('vehicle') && $this->vehicle) {
            return $this->vehicle->avatar_url;
        }

        return $this->getOriginal('avatar_url');
    }

    protected function assignedOrdersCount(): int
    {
        // Lists load the count with the drivers (withCount('orders'))
        if (isset($this->resource->orders_count)) {
            return (int) $this->resource->orders_count;
        }

        return $this->orders()->count();
    }

    /**
     * The current job's tracking number. Lists eager load the job as `currentOrder`
     * (the same row; `currentJob` is not loaded there, so the nested `current_job`
     * stays out of list rows), which answers without a query per row.
     */
    protected function currentJobTracking(): ?string
    {
        if (!$this->relationLoaded('currentJob') && $this->relationLoaded('currentOrder')) {
            return data_get($this, 'currentOrder.tracking');
        }

        return data_get($this, 'currentJob.tracking');
    }

    protected function currentOrderReference(): ?string
    {
        $this->loadMissing('currentOrder');
        $order = data_get($this, 'currentOrder');

        return data_get($order, 'tracking') ?? data_get($order, 'public_id');
    }

    public function getJobs(): AnonymousResourceCollection|FleetbaseResourceCollection
    {
        return Order::collection(
            $this->jobs()->with(
                [
                    'driverAssigned' => function ($query) {
                        $query->without('jobs');
                    },
                ]
            )->get()
        );
    }

    protected function formatDateOnly($date): ?string
    {
        if (!$date) {
            return null;
        }

        return method_exists($date, 'toDateString') ? $date->toDateString() : (string) $date;
    }

    /**
     * Transform the resource into an webhook payload.
     *
     * @return array
     */
    public function toWebhookPayload()
    {
        return [
            'id'                     => $this->public_id,
            'internal_id'            => $this->internal_id,
            'name'                   => $this->name,
            'email'                  => $this->email,
            'phone'                  => $this->phone,
            'photo_url'              => $this->photo_url,
            'license_expiry'         => $this->formatDateOnly($this->license_expiry),
            'vehicle'                => data_get($this, 'vehicle.public_id'),
            'current_job'            => data_get($this, 'currentJob.public_id'),
            'vendor'                 => data_get($this, 'vendor.public_id'),
            'location'               => Utils::castPoint($this->location),
            'heading'                => (int) data_get($this, 'heading', 0),
            'altitude'               => (int) data_get($this, 'altitude', 0),
            'speed'                  => (int) data_get($this, 'speed', 0),
            'country'                => data_get($this, 'country'),
            'currency'               => $this->currencyCode(),
            'city'                   => data_get($this, 'city', Utils::getCapitalCityFromCountryCode($this->country)),
            'online'                 => data_get($this, 'online', false),
            'online_since'           => $this->online_since,
            'break_started_at'       => $this->break_started_at,
            'current_status'         => data_get($this, 'current_status'),
            'status'                 => $this->status,
            'skills'                 => data_get($this, 'skills'),
            'max_travel_time'        => $this->max_travel_time,
            'max_distance'           => $this->max_distance,
            'time_window_start'      => $this->time_window_start,
            'time_window_end'        => $this->time_window_end,
            'meta'                   => data_get($this, 'meta', Utils::createObject()),
            'updated_at'             => $this->updated_at,
            'created_at'             => $this->created_at,
        ];
    }

    /**
     * The driver's own currency, else their country's, else the organisation's.
     */
    protected function currencyCode(): ?string
    {
        return data_get($this, 'currency') ?: (($this->country ? Utils::getCurrenyFromCountryCode($this->country) : null) ?: data_get($this, 'company.currency'));
    }
}
