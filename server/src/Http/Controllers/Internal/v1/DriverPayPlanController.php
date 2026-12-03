<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverPayPlan;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverPay;
use Fleetbase\FleetOps\Support\DriverPayCalculator;
use Fleetbase\FleetOps\Support\DriverPayPlans;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Driver pay plans, for the console (Settings › Driver pay, and a driver's Pay tab).
 *
 *   GET    fleet-ops/driver-pay/plans                          plans, currency, payout weekday
 *   POST   fleet-ops/driver-pay/plans                          a new plan
 *   PUT    fleet-ops/driver-pay/plans/{id}                     change a plan (applies to jobs finished after saving)
 *   DELETE fleet-ops/driver-pay/plans/{id}?move_to={id}        delete one, moving its drivers
 *   POST   fleet-ops/driver-pay/plans/{id}/default             make it the default
 *   GET    fleet-ops/driver-pay/plans/{id}/drivers             its drivers
 *   POST   fleet-ops/driver-pay/plans/{id}/drivers             put drivers on it
 *   POST   fleet-ops/driver-pay/preview                        what an order pays under a rule
 *   GET    fleet-ops/driver-pay/drivers/{driverId}             a driver's plan, override, week and jobs
 *   PUT    fleet-ops/driver-pay/drivers/{driverId}             their plan and override
 *   POST   fleet-ops/driver-pay/drivers/{driverId}/jobs/{orderId}/adjust   adjust one job's pay
 */
class DriverPayPlanController extends Controller
{
    protected function company(): string
    {
        return (string) session('company');
    }

    protected function me(): ?User
    {
        return session('user') ? User::where('uuid', session('user'))->first() : null;
    }

    protected function invalid(array $errors)
    {
        return response()->json(['errors' => array_values($errors), 'fields' => $errors], 422);
    }

    /* -- Plans. --------------------------------------------------------------------- */

    public function index()
    {
        $company  = $this->company();
        $plans    = DriverPayPlans::all($company);
        $settings = DriverPay::settings($company);

        return response()->json([
            'plans'          => $plans->map(fn ($plan) => DriverPayPlans::present($plan))->values(),
            'currency'       => DriverPayPlans::currency($company),
            'payout_weekday' => (int) $settings['payoutWeekday'],
        ]);
    }

    public function create(Request $request)
    {
        $company = $this->company();
        DriverPayPlans::ensureDefault($company);
        $input = (array) $request->input('plan', $request->except(['plan']));

        $errors = $this->planErrors($input, true);
        if ($errors) {
            return $this->invalid($errors);
        }

        $plan = DB::transaction(function () use ($company, $input) {
            $plan = DriverPayPlan::create([
                'company_uuid'    => $company,
                'name'            => trim((string) $input['name']),
                'description'     => (string) ($input['description'] ?? ''),
                'is_default'      => false,
                'pays_per_job'    => array_key_exists('pays_per_job', $input) ? filter_var($input['pays_per_job'], FILTER_VALIDATE_BOOLEAN) : true,
                'shows_pay'       => array_key_exists('shows_pay', $input) ? filter_var($input['shows_pay'], FILTER_VALIDATE_BOOLEAN) : true,
                'rule'            => DriverPayPlans::normalizeRule($input['rule'] ?? []),
                'updated_by_uuid' => session('user'),
            ]);
            if (filter_var($input['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $this->makeDefault($plan);
            }

            return $plan;
        });

        return response()->json(['plan' => DriverPayPlans::present($plan->fresh())]);
    }

    public function update(string $id, Request $request)
    {
        $plan = DriverPayPlans::find($this->company(), $id);
        if (!$plan) {
            return response()->error('Pay plan not found.', 404);
        }
        $input = (array) $request->input('plan', $request->except(['plan']));

        $errors = $this->planErrors($input, false, $plan);
        if ($errors) {
            return $this->invalid($errors);
        }
        if ($plan->is_default && array_key_exists('is_default', $input) && !filter_var($input['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            return $this->invalid(['is_default' => 'Make another plan the default instead: there is always one.']);
        }

        DB::transaction(function () use ($plan, $input) {
            if (array_key_exists('name', $input)) {
                $plan->name = trim((string) $input['name']);
            }
            if (array_key_exists('description', $input)) {
                $plan->description = (string) ($input['description'] ?? '');
            }
            if (array_key_exists('pays_per_job', $input)) {
                $plan->pays_per_job = filter_var($input['pays_per_job'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('shows_pay', $input)) {
                $plan->shows_pay = filter_var($input['shows_pay'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('rule', $input)) {
                $plan->rule = DriverPayPlans::normalizeRule($input['rule']);
            }
            $plan->updated_by_uuid = session('user');
            $plan->save();
            if (filter_var($input['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN) && !$plan->is_default) {
                $this->makeDefault($plan);
            }
        });

        $plan = $plan->fresh();

        return response()->json(['plan' => DriverPayPlans::present($plan), 'affected' => $this->affected($plan)]);
    }

    public function delete(string $id, Request $request)
    {
        $company = $this->company();
        $plan    = DriverPayPlans::find($company, $id);
        if (!$plan) {
            return response()->error('Pay plan not found.', 404);
        }
        if ($plan->is_default) {
            return response()->error('Make another plan the default before deleting this one.', 409, ['error' => 'Make another plan the default before deleting this one.', 'code' => 'plan_is_default']);
        }

        $drivers = DriverPayPlans::driversQuery($plan)->pluck('uuid')->all();
        if ($drivers) {
            $target = DriverPayPlans::find($company, $request->input('move_to'));
            if (!$target || $target->uuid === $plan->uuid) {
                $count   = count($drivers);
                $message = $count . ' driver' . ($count === 1 ? ' is' : 's are') . ' on this plan. Move them to another plan first.';

                return response()->error($message, 409, ['error' => $message, 'code' => 'plan_in_use', 'drivers' => $count]);
            }
            DriverPayPlans::setDriverPlan($drivers, $target->is_default ? null : $target->uuid);
        }
        $plan->delete();

        return response()->json(['ok' => true]);
    }

    public function setDefault(string $id)
    {
        $plan = DriverPayPlans::find($this->company(), $id);
        if (!$plan) {
            return response()->error('Pay plan not found.', 404);
        }
        DB::transaction(fn () => $this->makeDefault($plan));

        return response()->json(['plan' => DriverPayPlans::present($plan->fresh())]);
    }

    public function drivers(string $id)
    {
        $plan = DriverPayPlans::find($this->company(), $id);
        if (!$plan) {
            return response()->error('Pay plan not found.', 404);
        }
        $drivers = DriverPayPlans::driversQuery($plan)->with(['user'])->get();

        return response()->json([
            'drivers' => $drivers->map(fn (Driver $driver) => ['id' => $driver->public_id, 'name' => $driver->name, 'photo_url' => $driver->photo_url])->sortBy('name')->values(),
        ]);
    }

    public function assignDrivers(string $id, Request $request)
    {
        $company = $this->company();
        $plan    = DriverPayPlans::find($company, $id);
        if (!$plan) {
            return response()->error('Pay plan not found.', 404);
        }
        $ids = array_values(array_filter((array) $request->input('driver_ids', []), 'is_string'));
        if (!$ids) {
            return $this->invalid(['driver_ids' => 'Pick at least one driver.']);
        }
        $uuids = Driver::where('company_uuid', $company)->where(fn ($q) => $q->whereIn('public_id', $ids)->orWhereIn('uuid', $ids))->pluck('uuid')->all();
        if (!$uuids) {
            return response()->error('No such drivers.', 404);
        }
        DriverPayPlans::setDriverPlan($uuids, $plan->is_default ? null : $plan->uuid);

        return response()->json(['plan' => DriverPayPlans::present($plan->fresh())]);
    }

    /* -- Preview. ------------------------------------------------------------------- */

    public function preview(Request $request)
    {
        $company = $this->company();
        $rule    = $request->input('rule', []);
        $errors  = DriverPayPlans::ruleErrors($rule);
        $full    = DriverPayPlans::normalizeRule($rule);
        $errors += DriverPayPlans::limitErrors($full, DriverPayPlans::currency($company));
        if ($errors) {
            return $this->invalid($errors);
        }

        $asked = trim((string) $request->input('order', ''));
        $order = null;
        if ($asked !== '') {
            $order = Order::where('company_uuid', $company)->where(fn ($q) => $q->where('public_id', $asked)->orWhere('uuid', $asked))->first();
            if (!$order) {
                $tracking = DB::table('tracking_numbers')->where('company_uuid', $company)->where('tracking_number', $asked)->first(['uuid', 'owner_uuid']);
                if ($tracking) {
                    $order = Order::where('company_uuid', $company)->where(fn ($q) => $q->where('uuid', $tracking->owner_uuid)->orWhere('tracking_number_uuid', $tracking->uuid))->first();
                }
            }
            if (!$order) {
                return response()->error('No order with that ID or tracking number.', 404);
            }
        } else {
            $order = Order::where('company_uuid', $company)->whereIn('status', DriverPayCalculator::FINISHED)->orderByDesc('updated_at')->first();
        }

        // Whether the plan pays per job; `shows_pay` is read when it's absent (it once meant the same).
        $switch     = $request->has('pays_per_job') ? 'pays_per_job' : ($request->has('shows_pay') ? 'shows_pay' : null);
        $paysPerJob = $switch ? filter_var($request->input($switch), FILTER_VALIDATE_BOOLEAN) : true;

        return response()->json(DriverPayCalculator::preview($full, $order, $company, $paysPerJob));
    }

    /* -- A driver. -------------------------------------------------------------------- */

    public function driver(string $driverId, Request $request)
    {
        $driver = $this->findDriver($driverId);
        if (!$driver) {
            return response()->error('Driver not found.', 404);
        }

        return response()->json($this->driverPay($driver));
    }

    public function updateDriver(string $driverId, Request $request)
    {
        $company = $this->company();
        $driver  = $this->findDriver($driverId);
        if (!$driver) {
            return response()->error('Driver not found.', 404);
        }

        // The plan: an id, or null for the default.
        $plan = DriverPayPlans::effectivePlan($driver);
        if ($request->exists('plan_id')) {
            $planId = $request->input('plan_id');
            $target = $planId ? DriverPayPlans::find($company, $planId) : DriverPayPlans::ensureDefault($company);
            if (!$target) {
                return response()->error('Pay plan not found.', 404);
            }
            $plan = $target;
        }

        // The override, checked laid over the plan it will apply to.
        $override = DriverPayPlans::override($driver)['rule'] ?? null;
        $overrideChanged = false;
        if ($request->exists('override')) {
            $override = $request->input('override');
            $errors   = DriverPayPlans::ruleErrors($override, 'override');
            if ($override !== null && !is_array($override)) {
                $errors['override'] = 'The override must be an object, or null.';
            }
            if ($errors) {
                return $this->invalid($errors);
            }
            $overrideChanged = true;
        }
        $merged = DriverPayPlans::merge((array) $plan->rule, $override ?: null);
        if ($errors = DriverPayPlans::limitErrors($merged, DriverPayPlans::currency($company), 'override')) {
            return $this->invalid($errors);
        }

        if ($request->exists('plan_id')) {
            DriverPayPlans::setDriverPlan([$driver->uuid], $plan->is_default ? null : $plan->uuid);
        }
        if ($overrideChanged) {
            $diff = $override ? DriverPayPlans::diff((array) $plan->rule, $override) : null;
            DriverPayPlans::saveOverride($driver, $diff, $this->me());
        }

        return response()->json($this->driverPay(Driver::where('uuid', $driver->uuid)->first()));
    }

    public function adjust(string $driverId, string $orderId, Request $request)
    {
        $driver = $this->findDriver($driverId);
        if (!$driver) {
            return response()->error('Driver not found.', 404);
        }
        $order = Order::where('company_uuid', $this->company())->where('driver_assigned_uuid', $driver->uuid)
            ->where(fn ($q) => $q->where('public_id', $orderId)->orWhere('uuid', $orderId))->first();
        if (!$order) {
            return response()->error('No job of this driver with that order.', 404);
        }
        if (!in_array($order->status, DriverPayCalculator::FINISHED, true)) {
            return $this->invalid(['order' => 'Only a finished job can be adjusted.']);
        }
        $amount = $request->input('amount');
        if (!is_numeric($amount) || (int) $amount != $amount) {
            return $this->invalid(['amount' => 'The adjustment is a whole amount in minor units, plus or minus.']);
        }
        $reason = trim((string) $request->input('reason', ''));
        if ((int) $amount !== 0 && $reason === '') {
            return $this->invalid(['reason' => 'Say why the pay is adjusted.']);
        }

        DriverPayCalculator::adjust($order, (int) $amount, $reason ?: null, $this->me());

        return response()->json($this->jobRow($order->fresh()));
    }

    /* -- Helpers. ---------------------------------------------------------------------- */

    protected function findDriver(string $id): ?Driver
    {
        return Driver::where('company_uuid', $this->company())->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->with(['user'])->first();
    }

    protected function planErrors(array $input, bool $creating, ?DriverPayPlan $plan = null): array
    {
        $errors = [];
        if (($creating || array_key_exists('name', $input)) && trim((string) ($input['name'] ?? '')) === '') {
            $errors['name'] = 'Give the plan a name.';
        }
        if (array_key_exists('rule', $input)) {
            $errors += DriverPayPlans::ruleErrors($input['rule']);
            $errors += DriverPayPlans::limitErrors(DriverPayPlans::normalizeRule($input['rule']), DriverPayPlans::currency($this->company()));
        }

        return $errors;
    }

    protected function makeDefault(DriverPayPlan $plan): void
    {
        DriverPayPlan::where('company_uuid', $plan->company_uuid)->where('uuid', '!=', $plan->uuid)->where('is_default', true)->update(['is_default' => false]);
        $plan->is_default = true;
        $plan->save();
    }

    /** Jobs this week already finished by the plan's drivers (they keep their pay), and those still under way. */
    protected function affected(DriverPayPlan $plan): array
    {
        $drivers = DriverPayPlans::driversQuery($plan)->pluck('uuid');
        if ($drivers->isEmpty()) {
            return ['finished_this_week' => 0, 'in_progress' => 0];
        }
        $timezone = DB::table('companies')->where('uuid', $plan->company_uuid)->value('timezone');
        $from     = DriverPayPlans::weekStart(\Fleetbase\FleetOps\Support\DriverDaySummary::isTimezone($timezone) ? $timezone : config('app.timezone', 'UTC'))->utc();
        $orders   = fn () => DB::table('orders')->where('company_uuid', $plan->company_uuid)->whereIn('driver_assigned_uuid', $drivers)->whereNull('deleted_at');

        return [
            'finished_this_week' => $orders()->whereIn('status', DriverPayCalculator::FINISHED)->where('updated_at', '>=', $from)->count(),
            'in_progress'        => $orders()->whereNotIn('status', ['created', 'pending', 'completed', 'failed', 'canceled', 'cancelled', 'expired'])->where('started', 1)->count(),
        ];
    }

    protected function jobRow(Order $order): array
    {
        $stored   = DriverPayCalculator::stored($order) ?? [];
        $tracking = $order->tracking_number_uuid ? DB::table('tracking_numbers')->where('uuid', $order->tracking_number_uuid)->value('tracking_number') : null;
        $adjusted = $stored['adjustment'] ?? null;

        return [
            'order_id'        => $order->public_id,
            'tracking_number' => $tracking,
            'finished_at'     => $stored['finished_at'] ?? null,
            'outcome'         => $order->status === 'failed' ? 'attempt_failed' : 'completed',
            'lines'           => DriverPayCalculator::consoleLines((array) ($stored['lines'] ?? [])),
            'total'           => (int) ($stored['total'] ?? 0),
            'adjusted'        => $adjusted ? ['amount' => (int) $adjusted['amount'], 'reason' => $adjusted['reason'] ?? null, 'by' => $adjusted['by'] ?? null] : null,
        ];
    }

    protected function driverPay(Driver $driver): array
    {
        $assigned  = DriverPayPlans::assignedPlan($driver);
        $effective = $assigned ?? DriverPayPlans::ensureDefault($driver->company_uuid);
        $override  = DriverPayPlans::override($driver);
        $rule      = DriverPayPlans::merge((array) $effective->rule, $override['rule'] ?? null);
        $timezone  = DriverPay::timezoneOf($driver);
        $settings  = DriverPay::settings($driver->company_uuid);
        [$from, $to] = DriverPay::period('week', $timezone);

        $jobs    = DriverPay::jobs($driver, $from, $to, $settings, true);
        $counted = $jobs->where('status', '!=', 'on_hold');
        $total   = (int) $counted->sum(fn ($job) => $job['pay'] + $job['tip']);
        $count   = $jobs->count();
        $target  = DriverPayCalculator::weeklyTarget($driver, $rule, $timezone);
        $payout  = DriverPay::payoutDateFor($from, (int) $settings['payoutWeekday']);

        return [
            'driver'         => ['id' => $driver->public_id, 'name' => $driver->name],
            'plan'           => $assigned ? DriverPayPlans::present($assigned) : null,
            'effective_plan' => DriverPayPlans::present($effective),
            'override'       => $override['rule'] ?? null,
            'override_by'    => $override['by_name'] ?? null,
            'override_at'    => $override['at'] ?? null,
            'week'           => [
                'from'    => $from->toDateString(),
                'to'      => $to->copy()->subDay()->toDateString(),
                'total'   => $total,
                'jobs'    => $count,
                'tips'    => (int) $counted->sum('tip'),
                'average' => $count ? (int) round($total / $count) : 0,
                'target'  => $target ? ['done' => $target['done'], 'goal' => $target['goal'], 'bonus' => $target['bonus']] : null,
            ],
            'jobs'           => $jobs->map(fn ($job) => [
                'order_id'        => $job['id'],
                'tracking_number' => $job['tracking_number'],
                'finished_at'     => $job['finished_at'],
                'outcome'         => $job['outcome'],
                'lines'           => $job['lines'],
                'total'           => $job['total'],
                'adjusted'        => $job['adjusted'],
            ])->values(),
            'next_payout'    => ['date' => $payout->toDateString(), 'amount' => $total],
        ];
    }
}
