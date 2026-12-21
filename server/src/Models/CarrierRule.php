<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An overflow rule: orders nobody of one's own took within `wait_minutes`
 * go to a carrier. `conditions` narrows the orders (`order_types`,
 * `max_weight`, `from` and `until` as HH:MM); `accounts` names the carrier
 * accounts in the order they are tried; `approval_limit` is what a booking
 * may cost before a dispatcher is asked; `daily_budget` what the rule may
 * spend in a day.
 */
class CarrierRule extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    public const PICKS = ['cheapest', 'fastest', 'first'];

    protected $table = 'carrier_rules';

    protected $publicIdType = 'carrier_rule';

    protected $fillable = ['company_uuid', 'name', 'is_enabled', 'sort', 'wait_minutes', 'conditions', 'accounts', 'pick', 'approval_limit', 'daily_budget', 'currency'];

    protected $casts = [
        'conditions'     => Json::class,
        'accounts'       => Json::class,
        'is_enabled'     => 'boolean',
        'sort'           => 'integer',
        'wait_minutes'   => 'integer',
        'approval_limit' => 'integer',
        'daily_budget'   => 'integer',
    ];
}
