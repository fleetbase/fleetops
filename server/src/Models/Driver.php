<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\FleetOps\Casts\Point;
use Fleetbase\FleetOps\Models\Relations\MorphManyEveryName;
use Fleetbase\FleetOps\Models\Relations\MorphOneEveryName;
use Fleetbase\FleetOps\Scopes\DriverScope;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Support\Utils as FleetOpsUtils;
use Fleetbase\LaravelMysqlSpatial\Eloquent\SpatialTrait;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Fleetbase\Models\File;
use Fleetbase\Models\Model;
use Fleetbase\Models\Schedule;
use Fleetbase\Models\ScheduleAvailability;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Models\User;
use Fleetbase\Models\UserDevice;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasCustomFields;
use Fleetbase\Traits\HasInternalId;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\SendsWebhooks;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Broadcasting\Channel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\CausesActivity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Driver extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasInternalId;
    use TracksApiCredential;
    use HasApiModelBehavior;
    use HasApiModelCache;
    use Notifiable;
    use SendsWebhooks;
    use SpatialTrait;
    use HasSlug;
    use LogsActivity;
    use CausesActivity;
    use HasCustomFields;
    /**
     * Schedule item statuses in which a driver is expected on shift. The
     * `schedule_items.status` enum has no `active`; a shift a driver is
     * working is `in_progress`.
     */
    public const LIVE_SHIFT_STATUSES = ['pending', 'scheduled', 'confirmed', 'in_progress'];

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'drivers';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'driver';

    /**
     * The attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['drivers_license_number', 'user.name', 'user.email', 'user.phone'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        '_key',
        'public_id',
        'internal_id',
        'user_uuid',
        'company_uuid',
        'vehicle_uuid',
        'vendor_uuid',
        'current_job_uuid',
        'rating_average',
        'rating_count',
        'auth_token',
        'signup_token_used',
        'avatar_url',
        'drivers_license_number',
        'license_expiry',
        'location',
        'heading',
        'bearing',
        'altitude',
        'speed',
        'country',
        'currency',
        'city',
        'online',
        'online_since',
        'current_status',
        'slug',
        'status',
        'meta',
        // Orchestrator
        'skills',
        'max_travel_time',
        'max_distance',
        'time_window_start',
        'time_window_end',
    ];

    /**
     * Set attributes and defaults.
     *
     * @var array
     */
    protected $attributes = [
        'status' => 'available',
    ];

    /**
     * The attributes that are guarded and not mass assignable.
     *
     * @var array
     */
    protected $guarded = [];

    /**
     * The attributes that are spatial columns.
     *
     * @var array
     */
    protected $spatialFields = ['location'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'location'        => Point::class,
        'online'          => 'boolean',
        'online_since'    => 'datetime',
        // Set while the driver is on a break (Support\DriverBreaks): dispatch sees it, and offers wait.
        'break_started_at' => 'datetime',
        'meta'             => Json::class,
        'rating_average'   => 'float',
        'rating_count'     => 'integer',
        'license_expiry'   => 'date',
        // Orchestrator
        'skills'          => Json::class,
        'max_travel_time' => 'integer',
        'max_distance'    => 'integer',
    ];

    /**
     * Relationships to auto load with driver.
     *
     * @var array
     */
    protected $with = [];

    /**
     * Relation paths the cached driver lists depend on (fleetbase/core-api#301).
     *
     * Which drivers a list holds depends on the user (existence, name, email
     * and phone search), the vehicle (vehicle search) and the fleets (fleet
     * filter, through fleet_drivers). Internal lists also eager load the user,
     * vehicle, current order with its tracking number and custom field values,
     * and count the assigned orders (DriverFilter), so those tables are listed too.
     *
     * @var string[]
     */
    protected $apiCacheDependencies = ['user', 'vehicle', 'fleets', 'orders', 'currentOrder.trackingNumber', 'customFieldValues.customField'];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = [
        'current_job_id',
        'vehicle_id',
        'vendor_id',
        'photo_url',
        'name',
        'phone',
        'email',
        'rotation',
        'vehicle_name',
        'vehicle_avatar',
        'vendor_name',
    ];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = ['currentJob', 'vendor', 'vehicle', 'user', 'latitude', 'longitude', 'auth_token'];

    /**
     * Attributes that is filterable on this model.
     *
     * @var array
     */
    protected $filterParams = ['vendor', 'facilitator', 'customer', 'fleet', 'vehicle', 'photo_uuid', 'avatar_uuid', 'avatar_value'];

    /**
     * The session-agnostic columns for the model.
     *
     * @var array
     */
    protected $sessionAgnosticColumns = ['user_uuid'];

    /**
     * Get the activity log options for the model.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['*'])->logOnlyDirty();
    }

    /**
     * Get the options for generating the slug.
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('drivers_license_number')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /**
     * The "booting" method of the model.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();
        static::addGlobalScope(new DriverScope());
    }

    public function setLicenseExpiryAttribute($value): void
    {
        if (empty($value)) {
            if ($this->exists && !empty($this->getOriginal('license_expiry'))) {
                return;
            }

            $this->attributes['license_expiry'] = null;

            return;
        }

        $this->attributes['license_expiry'] = Carbon::parse($value)->toDateString();
    }

    /**
     * @return BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class)->select(['uuid', 'company_uuid', 'public_id', 'avatar_uuid', 'name', 'phone', 'email', 'timezone', 'type', 'status', 'last_login'])->without(['driver'])->withTrashed();
    }

    /**
     * @return BelongsTo
     */
    public function company()
    {
        return $this->belongsTo(\Fleetbase\Models\Company::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->select([
            'uuid',
            'vendor_uuid',
            'photo_uuid',
            'avatar_url',
            'public_id',
            'name',
            'internal_id',
            'location',
            'online',
            'updated_at',
            'created_at',
            'speed',
            'heading',
            'altitude',
            'year',
            'make',
            'model',
            'class',
            'color',
            'call_sign',
            'status',
            'specs',
            'vin_data',
            'telematics',
            'meta',
            'trim',
            'plate_number',
            DB::raw("CONCAT(vehicles.year, ' ', vehicles.make, ' ', vehicles.model, ' ', vehicles.trim, ' ', vehicles.plate_number) AS display_name"),
        ]);
    }

    public function vendor(): BelongsTo|Builder
    {
        return $this->belongsTo(Vendor::class)->select(['id', 'uuid', 'public_id', 'name']);
    }

    public function currentJob(): BelongsTo|Builder
    {
        return $this->belongsTo(Order::class)->without(['driver']);
    }

    public function currentOrder(): BelongsTo|Builder
    {
        return $this->belongsTo(Order::class, 'current_job_uuid')->without(['driver']);
    }

    public function jobs(): HasMany|Builder
    {
        return $this->hasMany(Order::class, 'driver_assigned_uuid')->without(['driver']);
    }

    public function orders(): HasMany|Builder
    {
        return $this->hasMany(Order::class, 'driver_assigned_uuid')->without(['driver']);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(Position::class, 'subject_uuid');
    }

    public function fleets(): HasManyThrough
    {
        return $this->hasManyThrough(Fleet::class, FleetDriver::class, 'driver_uuid', 'uuid', 'uuid', 'fleet_uuid');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class, 'user_uuid', 'user_uuid');
    }

    /**
     * Get all schedules assigned to this driver.
     * The driver acts as the polymorphic `subject` on the Schedule model.
     */
    public function schedules(): MorphMany
    {
        return $this->morphManyEveryName(Schedule::class, 'subject_type', 'subject_uuid');
    }

    /**
     * Get all individual schedule items (shifts) assigned to this driver.
     * The driver acts as the polymorphic `assignee` on the ScheduleItem model.
     */
    public function scheduleItems(): MorphMany
    {
        return $this->morphManyEveryName(ScheduleItem::class, 'assignee_type', 'assignee_uuid');
    }

    /**
     * The driver's current active shift — the ScheduleItem whose window
     * contains the current timestamp and whose status is 'scheduled' or 'active'.
     *
     * Exposed as an eager-loadable MorphOne so the order scheduler route can
     * request it via with: ['currentShift'] without triggering an N+1 query.
     * The FullCalendar resource timeline uses this to render shift-window
     * background events for each driver resource row.
     */
    public function currentShift(): MorphOne
    {
        return $this->morphOneEveryName(ScheduleItem::class, 'assignee_type', 'assignee_uuid')
            ->whereIn('status', static::LIVE_SHIFT_STATUSES)
            ->where('start_at', '<=', now())
            ->where('end_at', '>=', now())
            ->latest('start_at');
    }

    /**
     * Get the active schedule item (shift) for a given date.
     * Used by OrchestrationPayloadBuilder to inject time_window constraints.
     */
    public function activeShiftFor(?\DateTimeInterface $date = null): ?ScheduleItem
    {
        $date = $date ?? now();

        return $this->scheduleItems()
            ->whereDate('start_at', $date)
            ->whereIn('status', static::LIVE_SHIFT_STATUSES)
            ->orderBy('start_at')
            ->first();
    }

    /**
     * Get all availability records (time-off, preferred hours) for this driver.
     * The driver acts as the polymorphic `subject` on the ScheduleAvailability model.
     */
    public function availabilities(): MorphMany
    {
        return $this->morphManyEveryName(ScheduleAvailability::class, 'subject_type', 'subject_uuid');
    }

    /**
     * A morph-many over *_uuid columns that finds the rows stored under any of the
     * driver's names: the platform stores schedules under the class, while a driver
     * writes under its first alias ("Fleetbase\Models\Driver").
     */
    protected function morphManyEveryName(string $related, string $type, string $id): MorphManyEveryName
    {
        $instance = $this->newRelatedInstance($related);

        return new MorphManyEveryName($instance->newQuery(), $this, $instance->qualifyColumn($type), $instance->qualifyColumn($id), $this->getKeyName());
    }

    /**
     * The morph-one counterpart of morphManyEveryName().
     */
    protected function morphOneEveryName(string $related, string $type, string $id): MorphOneEveryName
    {
        $instance = $this->newRelatedInstance($related);

        return new MorphOneEveryName($instance->newQuery(), $this, $instance->qualifyColumn($type), $instance->qualifyColumn($id), $this->getKeyName());
    }

    /**
     * Get avatar url.
     */
    public function getAvatarUrlAttribute($value): ?string
    {
        // if vehicle assigned us the vehicle avatar
        $this->loadMissing('vehicle');
        if ($this->vehicle) {
            return $this->vehicle->avatar_url;
        }

        if (!$value) {
            return static::getAvatar();
        }

        if (Str::isUuid($value)) {
            return static::getAvatar($value);
        }

        // legacy rows hold an absolute URL; re-sign it if it points into the private media bucket
        return Utils::signStoredFileUrl($value);
    }

    /**
     * Get an avatar url by key.
     *
     * @param string $key
     */
    public static function getAvatar($key = 'moto-driver'): ?string
    {
        if (Str::isUuid($key)) {
            $file = File::where('uuid', $key)->first();
            if ($file) {
                return $file->url;
            }

            return null;
        }

        // Custom avatars are keyed "Custom: {file name}" and the built-in options win
        // every other key, so only a custom key needs the files query (which ran once
        // per serialized row, audit C-7).
        if (!is_string($key) || !Str::startsWith($key, 'Custom: ')) {
            return static::getAvatarOptions(includeCustom: false)->get($key);
        }

        return static::getAvatarOptions()->get($key);
    }

    /**
     * Get all avatar options for a vehicle.
     */
    public static function getAvatarOptions(bool $includeCustom = true): Collection
    {
        $options = [
            'moto-driver.png',
        ];

        // Get custom avatars
        $customAvatars = collect(($includeCustom ? File::where('type', 'driver-avatar')->get() : collect())->mapWithKeys(
            function ($file) {
                $key = str_replace(['.svg', '.png'], '', 'Custom: ' . $file->original_filename);

                return [$key => $file->uuid];
            }
        )->toArray());

        // Create default avatars included from fleetbase
        $avatars = collect($options)->mapWithKeys(
            function ($option) {
                $key = str_replace(['.svg', '.png'], '', $option);

                return [$key => Utils::assetFromFleetbase('static/driver-icons/' . $option)];
            }
        );

        return $customAvatars->merge($avatars);
    }

    /**
     * Specifies the user's FCM tokens.
     */
    public function routeNotificationForFcm(): array
    {
        return UserDevice::installTokens($this->devices, 'android');
    }

    /**
     * Specifies the user's APNS tokens.
     */
    public function routeNotificationForApn(): array
    {
        return UserDevice::installTokens($this->devices, 'ios');
    }

    /**
     * The devices that registered with a push app, for the PushAppChannel.
     */
    public function routeNotificationForPushApp()
    {
        return collect($this->devices)->filter(fn ($device) => !empty($device->push_app_uuid))->values();
    }

    /**
     * The channels the driver receives notification broadcasts on.
     *
     * @param \Illuminate\Notifications\Notification $notification
     *
     * @return Channel
     */
    public function receivesBroadcastNotificationsOn($notification)
    {
        return new Channel('driver.' . $this->public_id);
    }

    /**
     * Get the drivers rotation.
     */
    public function getRotationAttribute(): float
    {
        return round($this->heading / 360 + 180);
    }

    /**
     * Get assigned vehicle assigned name.
     */
    public function getCurrentJobIdAttribute(): ?string
    {
        return $this->currentJob()->value('public_id');
    }

    /**
     * Get assigned vehicle assigned name.
     */
    public function getVehicleNameAttribute(): ?string
    {
        $this->loadMissing('vehicle');

        return $this->vehicle ? $this->vehicle->display_name : null;
    }

    /**
     * Get assigned vehicles public ID.
     */
    public function getVehicleIdAttribute(): ?string
    {
        return $this->vehicle()->value('public_id');
    }

    /**
     * Get assigned vehicles public ID.
     */
    public function getVehicleAvatarAttribute()
    {
        if ($this->isVehicleNotAssigned()) {
            return Vehicle::getAvatar();
        }

        // An eager loaded vehicle answers without a query per row
        if ($this->relationLoaded('vehicle')) {
            return $this->vehicle?->avatar_url;
        }

        return $this->vehicle()->value('avatar_url');
    }

    /**
     * Get drivers vendor ID.
     */
    public function getVendorIdAttribute()
    {
        if (!$this->vendor_uuid) {
            return null;
        }

        if ($this->relationLoaded('vendor')) {
            return $this->vendor?->public_id;
        }

        return $this->vendor()->select(['uuid', 'public_id', 'name'])->value('public_id');
    }

    /**
     * Get drivers vendor name.
     */
    public function getVendorNameAttribute()
    {
        // No vendor, no query; an eager loaded vendor answers without one
        if (!$this->vendor_uuid) {
            return null;
        }

        if ($this->relationLoaded('vendor')) {
            return $this->vendor?->name;
        }

        // Read for a whole list at once, apart from `vendor`, which would send the vendor too (Support\ListPreload)
        if ($this->relationLoaded('vendor_name_record')) {
            return $this->getRelation('vendor_name_record')?->name;
        }

        return $this->vendor()->select(['uuid', 'public_id', 'name'])->value('name');
    }

    /**
     * Get drivers photo URL attribute.
     */
    public function getPhotoAttribute()
    {
        return data_get($this, 'user.avatar');
    }

    /**
     * Get drivers photo URL attribute.
     */
    public function getPhotoUrlAttribute()
    {
        return data_get($this, 'user.avatarUrl');
    }

    /**
     * Get drivers name.
     */
    public function getNameAttribute()
    {
        return data_get($this, 'user.name');
    }

    /**
     * Get drivers phone number.
     */
    public function getPhoneAttribute()
    {
        return data_get($this, 'user.phone');
    }

    /**
     * Get drivers email.
     */
    public function getEmailAttribute()
    {
        return data_get($this, 'user.email');
    }

    /**
     * Set the driver status attribute.
     */
    public function setStatusAttribute(?string $status = 'available'): void
    {
        $this->attributes['status'] = $status === null || $status === 'active' ? 'available' : $status;
    }

    /**
     * Alias for `unassignCurrentJob`: Unassigns the current order from the driver.
     *
     * @return bool True if the driver was unassigned and the changes were saved, false otherwise
     */
    public function unassignCurrentOrder(): bool
    {
        return $this->unassignCurrentJob();
    }

    /**
     * Unassigns the current order from the driver.
     *
     * @return bool True if the driver was unassigned and the changes were saved, false otherwise
     */
    public function unassignCurrentJob(): bool
    {
        return $this->update(['current_job_uuid' => null]);
    }

    /**
     * Assigns the specified vehicle to the current driver.
     *
     * This method performs the following actions:
     * 1. Unassigns the vehicle from any other drivers by setting their `vehicle_uuid` to `null`.
     * 2. Assigns the vehicle to the current driver by updating the vehicle's `driver_uuid`.
     * 3. Associates the vehicle with the current driver instance.
     * 4. Saves the changes to persist the assignment.
     *
     * @param Vehicle $vehicle the vehicle instance to assign to the driver
     *
     * @return $this returns the current driver instance after assignment
     *
     * @throws \Exception if the vehicle assignment fails
     */
    public function assignVehicle(Vehicle $vehicle): self
    {
        // Unassign vehicle from other drivers. This driver is skipped: when it already holds the
        // vehicle the save below isn't dirty, so it would not write the vehicle back
        static::where('vehicle_uuid', $vehicle->uuid)
            ->when($this->uuid, fn ($query) => $query->where('uuid', '!=', $this->uuid))
            ->update(['vehicle_uuid' => null]);
        static::invalidateApiCacheManually($vehicle->company_uuid ?? $this->company_uuid);

        // Set this vehicle to the driver instance
        $this->setVehicle($vehicle);
        $this->save();

        return $this;
    }

    /**
     * Sets the vehicle for the current driver instance.
     *
     * This method updates the `vehicle_uuid` attribute of the driver and establishes
     * the relationship between the driver and the vehicle model instance.
     *
     * @param Vehicle $vehicle the vehicle instance to associate with the driver
     *
     * @return $this returns the current driver instance after setting the vehicle
     */
    public function setVehicle(Vehicle $vehicle)
    {
        // Update the driver's vehicle UUID
        $this->vehicle_uuid = $vehicle->uuid;

        // Establish the relationship with the vehicle
        $this->setRelation('vehicle', $vehicle);

        return $this;
    }

    /**
     * Checks if the vehicle is assigned to the driver.
     *
     * @return bool True if the vehicle is assigned, false otherwise
     */
    public function isVehicleAssigned()
    {
        return $this->isVehicleNotAssigned() === false;
    }

    /**
     * Checks if the vehicle is not assigned to the driver.
     *
     * @return bool True if the vehicle is not assigned, false otherwise
     */
    public function isVehicleNotAssigned()
    {
        return !$this->vehicle_uuid;
    }

    /**
     * Retrieves the driver's current order if available.
     *
     * @return ?Order the current order or null if none exists
     */
    public function getCurrentOrder(): ?Order
    {
        $this->loadMissing('currentOrder');

        if ($this->currentOrder) {
            $this->currentOrder->loadMissing('payload');
        }

        return $this->currentOrder ?? null;
    }

    /**
     * Retrieves the last known position of the driver within the current company context.
     *
     * @return ?Position the last recorded position or null if none exists
     */
    public function getLastKnownPosition(): ?Position
    {
        return $this->positions()
        ->where('company_uuid', session('company', $this->company_uuid))
        ->latest()
        ->first();
    }

    /**
     * Creates a new position record for the driver, considering the context of an order.
     *
     * A new position is recorded if it is the first position for the driver or if the driver
     * has moved more than 50 meters from their last recorded position.
     *
     * @param ?Order $order the order context to associate with the position (optional)
     *
     * @return ?Position the created position or null if no new position was recorded
     */
    public function createPositionWithOrderContext(?Order $order = null): ?Position
    {
        $lastPosition = $this->getLastKnownPosition();
        $currentOrder = $order instanceof Order ? $order : $this->getCurrentOrder();
        $destination  = $currentOrder?->payload?->getPickupOrCurrentWaypoint();

        $positionData = [
            'company_uuid'     => session('company', $this->company_uuid),
            'subject_uuid'     => $this->uuid,
            'subject_type'     => $this->getMorphClass(),
            'coordinates'      => $this->location,
            'altitude'         => $this->altitude,
            'heading'          => $this->heading,
            'speed'            => $this->speed,
            'order_uuid'       => $currentOrder?->uuid,
            'destination_uuid' => $destination?->uuid,
        ];

        $isFirstPosition = is_null($lastPosition);
        $isPast50Meters  = $lastPosition && FleetOpsUtils::vincentyGreatCircleDistance($this->location, $lastPosition->coordinates) > 50;

        // Create a position if it's the first one or the driver has moved significantly
        return ($isFirstPosition || $isPast50Meters) ? Position::create($positionData) : null;
    }

    /**
     * Creates a new position for the vehicle.
     */
    public function createPosition(array $attributes = [], Model|string|null $destination = null): ?Position
    {
        if (!isset($attributes['coordinates']) && isset($attributes['location'])) {
            $attributes['coordinates'] = $attributes['location'];
        }

        if (!isset($attributes['coordinates']) && isset($attributes['latitude']) && isset($attributes['longitude'])) {
            $attributes['coordinates'] = new SpatialPoint($attributes['latitude'], $attributes['longitude']);
        }

        // handle destination if set
        $destinationUuid = Str::isUuid($destination) ? $destination : data_get($destination, 'uuid');

        return Position::create([
            ...Arr::only($attributes, ['coordinates', 'heading', 'bearing', 'speed', 'altitude', 'order_uuid']),
            'subject_uuid'     => $this->uuid,
            'subject_type'     => $this->getMorphClass(),
            'company_uuid'     => $this->company_uuid,
            'destination_uuid' => $destinationUuid,
        ]);
    }

    /**
     * Get the user relationship from the driver.
     */
    public function getUser(): ?User
    {
        // get user
        $user = $this->load(['user'])->user;

        if (empty($user) && Str::isUuid($this->user_uuid)) {
            $user = User::where('uuid', $this->user_uuid)->first();
        }

        return $user;
    }

    public static function createFromImport(array $row, bool $saveInstance = false): Driver
    {
        // Filter array for null key values
        $row = array_filter($row);

        // Get driver columns
        $name                 = Utils::or($row, ['name', 'full_name', 'first_name', 'driver', 'person']);
        $phone                = Utils::or($row, ['phone', 'mobile', 'phone_number', 'number', 'cell', 'cell_phone', 'mobile_number', 'contact_number', 'tel', 'telephone', 'telephone_number']);
        $email                = Utils::or($row, ['email', 'email_address']);
        $country              = Utils::or($row, ['country', 'country_name']);
        $driversLicenseNumber = Utils::or($row, ['drivers_license', 'driver_license', 'drivers_license_number', 'driver_license_number', 'license', 'driver_id', 'driver_identification', 'driver_identification_number']);
        $vehicleName          = Utils::or($row, ['vehicle', 'vehicle_name', 'vehicle_id', 'vehicle_id_number', 'vehicle_number', 'vehicle_plate', 'vehicle_plate_number', 'vin', 'vehicle_vin', 'vehicle_identification_number']);
        $password             = Utils::get($row, 'password');

        // Fix phone number format
        $phone = Utils::fixPhone($phone);

        // Try to find existing user
        $user = User::where(function ($query) use ($email, $phone) {
            $query->where('email', $email);
            $query->orWhere('phone', $phone);
        })->whereHas('companies', function ($query) {
            $query->where('company_uuid', session('company'));
        })->first();

        // If no user exists create new user for driver profile
        if (!$user) {
            $user = User::newUserWithRequestInfo(request(), [
                'company_uuid' => session('company'),
                'name'         => $name,
                'phone'        => $phone,
                'email'        => $email,
                'username'     => Str::slug($name . '_' . Str::random(4), '_'),
                'status'       => 'active',
            ]);

            // if password is provided
            if ($password) {
                $user->password = $password;
            }

            // save the user
            $user->save();
        }

        // Fix country format
        if (is_string($country) && strlen($country) > 2) {
            $country = Utils::getCountryCodeByName($country);
        }

        // Attempt to resolve vehicle from column and assign to driver
        $vehicle = null;
        if ($vehicleName) {
            $vehicle = Vehicle::findByName($vehicleName);
        }

        // Create driver
        $driver = new static([
            'company_uuid'           => session('company'),
            'user_uuid'              => $user->uuid,
            'drivers_license_number' => $driversLicenseNumber,
            'country'                => $country,
            'status'                 => 'available',
            'location'               => Utils::parsePointToWkt(new Point(0, 0)),
        ]);

        // If vehicle resolved
        if ($vehicle) {
            $driver->vehicle_uuid = $vehicle->uuid;
        }

        if ($saveInstance === true) {
            $driver->save();
        }

        return $driver;
    }

    public static function findByIdentifier(?string $identifier = null): ?Driver
    {
        if (is_null($identifier)) {
            return null;
        }

        return static::where('company_uuid', session('company'))->where(function ($query) use ($identifier) {
            $query->whereHas('user', function ($query) use ($identifier) {
                $query->whereRaw('lower(name) like ?', ['%' . strtolower($identifier) . '%'])->orWhere('email', $identifier)->orWhere('phone', $identifier);
            })->orWhere(function ($query) use ($identifier) {
                $query->where('public_id', $identifier)->orWhere('drivers_license_number', $identifier);
            });
        })->first();
    }
}
