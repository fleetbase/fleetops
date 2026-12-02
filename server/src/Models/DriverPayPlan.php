<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One way of paying drivers. Written and read by Support\DriverPayPlans; the
 * rule's shape is Support\DriverPayPlans::normalizeRule().
 */
class DriverPayPlan extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    protected $table = 'driver_pay_plans';

    protected $publicIdType = 'pay_plan';

    protected $fillable = [
        'company_uuid',
        'name',
        'description',
        'is_default',
        'shows_pay',
        'rule',
        'updated_by_uuid',
    ];

    protected $casts = [
        'rule'       => Json::class,
        'is_default' => 'boolean',
        'shows_pay'  => 'boolean',
    ];

    public function drivers(): HasMany
    {
        return $this->hasMany(Driver::class, 'driver_pay_plan_uuid', 'uuid');
    }
}
