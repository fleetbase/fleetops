<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\FleetOps\Casts\Point;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\LaravelMysqlSpatial\Eloquent\SpatialTrait;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasCustomFields;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FuelReport extends Model
{
    use HasUuid;
    use TracksApiCredential;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasApiModelCache;
    use SpatialTrait;
    use Searchable;
    use HasCustomFields;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'fuel_reports';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'fuel_report';

    /**
     * These attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['report', 'vehicle.name', 'driver.name'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'company_uuid',
        'driver_uuid',
        'vehicle_uuid',
        'reported_by_uuid',
        'report',
        'odometer',
        'location',
        'amount',
        'currency',
        'volume',
        'metric_unit',
        'meta',
        'status',
    ];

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
        'location' => Point::class,
        'meta'     => Json::class,
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['vehicle_name', 'driver_name', 'reporter_name', 'source', 'provider', 'fuel_provider_transaction_uuid'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = ['driver', 'vehicle'];

    /**
     * Filterable attributes/parameters.
     *
     * @var array
     */
    protected $filterParams = ['type', 'status', 'reporter'];

    /**
     * Set the parcel fee as only numbers.
     *
     * @void
     */
    public function setAmountAttribute($value)
    {
        $this->attributes['amount'] = Utils::numbersOnly($value);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->without(['vehicle']);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->without(['driver']);
    }

    /**
     * @return BelongsTo
     */
    public function reportedBy()
    {
        return $this->belongsTo(User::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_uuid');
    }

    /**
     * Files attached to the report: the receipt a driver photographed at the
     * pump. Attached the way an issue's photos are, by uploading a file whose
     * subject is this report.
     */
    public function files(): HasMany
    {
        return $this->hasMany(\Fleetbase\Models\File::class, 'subject_uuid', 'uuid')->latest();
    }

    /**
     * Bootstrap the model.
     *
     * `location` is declared nullable in CreateFuelReportRequest but the column is
     * POINT NOT NULL, so a report created without one failed outright with
     * SQLSTATE[HY000] 1364 "Field 'location' doesn't have a default value" — a 500 for
     * a request the validator had just accepted. Mirrors Device and Sensor, which
     * default their spatial columns the same way.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $fuelReport) {
            if (empty($fuelReport->location)) {
                $fuelReport->location = new SpatialPoint(0, 0);
            }
        });
    }

    /**
     * Get the driver's name assigned to vehicle.
     *
     * @var Model
     */
    public function getDriverNameAttribute()
    {
        return data_get($this, 'driver.name');
    }

    /**
     * Get the vehicless name.
     *
     * @var Model
     */
    public function getVehicleNameAttribute()
    {
        return data_get($this, 'vehicle.display_name');
    }

    /**
     * Get the vehicless name.
     *
     * @var Model
     */
    public function getReporterNameAttribute()
    {
        return data_get($this, 'reportedBy.name');
    }

    /** Where the driver filled up, as they wrote it. Kept in `meta`: the table has no column for it. */
    public function getStationAttribute(): ?string
    {
        return data_get($this, 'meta.station');
    }

    /** What went in the tank ("diesel", "petrol 95"), as the driver wrote it. Kept in `meta`. */
    public function getFuelTypeAttribute(): ?string
    {
        return data_get($this, 'meta.fuel_type');
    }

    /** When the fill-up happened, as the receipt said (ISO 8601). Kept in `meta`; the report may be sent later. */
    public function getFilledAtAttribute(): ?string
    {
        return data_get($this, 'meta.filled_at');
    }

    /** What the driver's app noticed and the driver saved anyway: "odometer_behind", "over_tank", "price_off". */
    public function getFlagsAttribute(): array
    {
        return array_values(array_filter((array) data_get($this, 'meta.flags', []), 'is_string'));
    }

    public function getSourceAttribute(): ?string
    {
        return data_get($this, 'meta.source');
    }

    public function getProviderAttribute(): ?string
    {
        return data_get($this, 'meta.provider');
    }

    public function getFuelProviderTransactionUuidAttribute(): ?string
    {
        return data_get($this, 'meta.fuel_provider_transaction_uuid');
    }

    public static function createFromImport(array $row, bool $saveInstance = false): FuelReport
    {
        // Filter array for null key values
        $row = array_filter($row);

        // Get fuelReport columns
        $reporterName   = Utils::or($row, ['reporter', 'reporter_name', 'reported_by', 'reported_by_name']);
        $report         = Utils::or($row, ['report', 'fuel_report', 'content', 'info']);
        $odometer       = Utils::or($row, ['odometer', 'usage']);
        $amount         = Utils::or($row, ['amount', 'cost', 'price']);
        $currency       = Utils::or($row, ['currency', 'amount_currency']);
        $volume         = Utils::or($row, ['volume', 'fuel_amount', 'fuel_volume', 'gas_amount', 'gas_volume']);
        $metricUnit     = Utils::or($row, ['volume_unit', 'fuel_unit', 'metric', 'metric_unit', 'gas_unit'], 'l');
        $driverName     = Utils::or($row, ['driver', 'driver_name']);
        $vehicleName    = Utils::or($row, ['vehicle', 'vehicle_name']);
        $status         = Utils::or($row, ['status', 'fuel_status'], 'pending');
        $latitude       = Utils::or($row, ['latitude', 'lat']);
        $longitude      = Utils::or($row, ['longitude', 'lng', 'long']);

        $locationValue = data_get($row, 'location');
        if ($latitude && $longitude) {
            $location = new Point($latitude, $longitude);
        } elseif (filled($locationValue)) {
            $location = Utils::getPointFromMixed(Utils::arrayFrom($locationValue));
        } else {
            // Rows without any location column fall back to the empty point below
            $location = null;
        }

        // Resolve relations
        $reporter = is_string($reporterName) ? User::whereRaw('lower(name) like ?', ['%' . strtolower($reporterName) . '%'])->first() : null;
        $driver   = is_string($driverName) ? Driver::findByIdentifier($driverName) : null;
        $vehicle  = is_string($vehicleName) ? Vehicle::findByName($vehicleName) : null;

        // Create fuelReport
        $fuelReport = new static([
            'company_uuid'    => session('company'),
            'report'          => $report,
            'odometer'        => $odometer,
            'amount'          => Utils::numbersOnly($amount),
            'currency'        => $currency,
            'volume'          => $volume,
            'metric_unit'     => $metricUnit,
            'status'          => $status,
            'location'        => Utils::parsePointToWkt($location ?? new Point(0, 0)),
        ]);

        if ($reporter) {
            $fuelReport->reported_by_uuid = $reporter->uuid;
        }

        if ($driver) {
            $fuelReport->driver_uuid = $driver->uuid;
        }

        if ($vehicle) {
            $fuelReport->vehicle_uuid = $vehicle->uuid;
        }

        if ($saveInstance === true) {
            $fuelReport->save();
        }

        return $fuelReport;
    }
}
