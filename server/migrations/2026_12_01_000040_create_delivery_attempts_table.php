<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Failed delivery attempts, one row each.
 *
 * They were kept as JSON on the order (`orders.meta.delivery_attempts`), which could not be
 * listed, filtered or reported on across orders. Each attempt becomes a row here, and the
 * meta key is removed from the orders once its attempts are copied.
 *
 * `status`:      awaiting_dispatch (dispatch has to answer, or the driver asked for another day),
 *                applied (the outcome took effect), returned (the parcel is back at the depot)
 * `outcome`:     try_later | neighbour | safe_place | depot | reschedule, null while dispatch decides
 * `decided_by`:  driver | dispatch | fallback (nobody answered in time)
 * `decide_by`:   when the organisation's fallback applies to an attempt waiting for dispatch
 * `instruction`: dispatch's answer ({ outcome, message, date, by, by_name, at })
 * `meta`:        depot ({ id, name }), moved, reschedule_asked, overridden ({ from, at, by, by_name }),
 *                proof (the delivering proof's public id), resume_status / resume_waypoint_status
 *                (the step the order and its waypoint were at before the attempt)
 *
 * Photos and signatures of an attempt are proofs whose subject is the attempt (they keep
 * their `order_uuid`, so the order's proofs still list them).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('delivery_attempts')) {
            Schema::create('delivery_attempts', function (Blueprint $table) {
                $table->increments('id');
                $table->uuid('uuid')->unique();
                $table->string('public_id', 191)->nullable()->unique();
                $table->uuid('company_uuid')->nullable();
                $table->uuid('order_uuid');
                $table->uuid('waypoint_uuid')->nullable();
                $table->uuid('place_uuid')->nullable();
                $table->uuid('driver_uuid')->nullable();
                $table->uuid('vehicle_uuid')->nullable();
                $table->uuid('work_order_uuid')->nullable();
                $table->unsignedInteger('number')->default(1);
                $table->string('reason', 32);
                $table->text('note')->nullable();
                $table->json('calls')->nullable();
                $table->point('location')->nullable();
                $table->integer('distance_m')->nullable();
                $table->string('outcome', 32)->nullable();
                $table->string('status', 32)->default('awaiting_dispatch');
                $table->string('decided_by', 16)->nullable();
                $table->uuid('decided_by_user_uuid')->nullable();
                $table->timestamp('decide_by')->nullable();
                $table->json('instruction')->nullable();
                $table->string('neighbour_name', 120)->nullable();
                $table->string('neighbour_house', 60)->nullable();
                $table->string('safe_place', 200)->nullable();
                $table->date('rescheduled_for')->nullable();
                $table->timestamp('occurred_at')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['company_uuid', 'created_at'], 'delivery_attempts_company_created_index');
                $table->index('order_uuid');
                $table->index('driver_uuid');
                $table->index('reason');
                $table->index('outcome');
            });
        }

        $this->moveAttemptsOutOfOrderMeta();
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_attempts');
    }

    /**
     * Copies every `orders.meta.delivery_attempts` entry into the table (an attempt already
     * there, by its id, is skipped), points its photos and signature at the attempt, and
     * removes the meta key from the order.
     */
    protected function moveAttemptsOutOfOrderMeta(): void
    {
        DB::table('orders')
            ->whereNotNull('meta')
            ->where('meta', 'like', '%delivery_attempts%')
            ->chunkById(100, function ($orders) {
                foreach ($orders as $order) {
                    $meta = json_decode((string) $order->meta, true);
                    if (!is_array($meta) || !array_key_exists('delivery_attempts', $meta)) {
                        continue;
                    }

                    $attempts = is_array($meta['delivery_attempts']) ? $meta['delivery_attempts'] : [];
                    DB::transaction(function () use ($order, $meta, $attempts) {
                        foreach ($attempts as $attempt) {
                            if (is_array($attempt) && !empty($attempt['id'])) {
                                $this->copyAttempt($order, $attempt);
                            }
                        }

                        unset($meta['delivery_attempts']);
                        DB::table('orders')->where('id', $order->id)->update(['meta' => json_encode((object) $meta)]);
                    });
                }
            });
    }

    protected function copyAttempt(object $order, array $attempt): void
    {
        if (DB::table('delivery_attempts')->where('public_id', $attempt['id'])->exists()) {
            return;
        }

        $place    = !empty($attempt['waypoint']) ? DB::table('places')->where('public_id', $attempt['waypoint'])->first(['uuid']) : null;
        $waypoint = $place && $order->payload_uuid ? DB::table('waypoints')->where('payload_uuid', $order->payload_uuid)->where('place_uuid', $place->uuid)->whereNull('deleted_at')->first(['uuid']) : null;
        $driver   = !empty($attempt['driver']) ? DB::table('drivers')->where('public_id', $attempt['driver'])->first(['uuid', 'vehicle_uuid']) : null;
        $work     = !empty($attempt['work_order']) && Schema::hasTable('work_orders') ? DB::table('work_orders')->where('public_id', $attempt['work_order'])->first(['uuid']) : null;
        $byUser   = !empty($attempt['instruction']['by']) ? DB::table('users')->where('public_id', $attempt['instruction']['by'])->first(['uuid']) : null;
        $lat      = data_get($attempt, 'location.latitude');
        $lng      = data_get($attempt, 'location.longitude');
        $time     = fn ($value) => is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone(config('app.timezone'))->toDateTimeString() : null;
        $uuid     = (string) Str::uuid();

        $extra = array_filter([
            'depot'            => $attempt['depot'] ?? null,
            'moved'            => $attempt['moved'] ?? null,
            'reschedule_asked' => $attempt['reschedule_asked'] ?? null,
            'overridden'       => $attempt['overridden'] ?? null,
            'proof'            => $attempt['proof'] ?? null,
        ], fn ($value) => $value !== null);

        DB::table('delivery_attempts')->insert([
            'uuid'                 => $uuid,
            'public_id'            => $attempt['id'],
            'company_uuid'         => $order->company_uuid,
            'order_uuid'           => $order->uuid,
            'waypoint_uuid'        => $waypoint?->uuid,
            'place_uuid'           => $place?->uuid,
            'driver_uuid'          => $driver?->uuid,
            'vehicle_uuid'         => $driver?->vehicle_uuid,
            'work_order_uuid'      => $work?->uuid,
            'number'               => (int) ($attempt['number'] ?? 1),
            'reason'               => (string) ($attempt['reason'] ?? 'other'),
            'note'                 => $attempt['note'] ?? null,
            'calls'                => json_encode(array_values((array) ($attempt['calls'] ?? []))),
            'location'             => is_numeric($lat) && is_numeric($lng) ? DB::raw(sprintf("ST_GeomFromText('POINT(%F %F)')", (float) $lng, (float) $lat)) : null,
            'distance_m'           => isset($attempt['distance_m']) ? (int) $attempt['distance_m'] : null,
            'outcome'              => $attempt['outcome'] ?? null,
            'status'               => $attempt['status'] ?? 'awaiting_dispatch',
            'decided_by'           => $attempt['decided_by'] ?? null,
            'decided_by_user_uuid' => $byUser?->uuid,
            'decide_by'            => $time($attempt['decide_by'] ?? null),
            'instruction'          => !empty($attempt['instruction']) ? json_encode($attempt['instruction']) : null,
            'neighbour_name'       => data_get($attempt, 'neighbour.name'),
            'neighbour_house'      => data_get($attempt, 'neighbour.house'),
            'safe_place'           => $attempt['safe_place'] ?? null,
            'rescheduled_for'      => !empty($attempt['reschedule_date']) ? Carbon::parse($attempt['reschedule_date'])->toDateString() : null,
            'occurred_at'          => $time($attempt['occurred_at'] ?? null),
            'applied_at'           => $time($attempt['applied_at'] ?? null),
            'returned_at'          => $time($attempt['returned_at'] ?? null),
            'meta'                 => json_encode((object) $extra),
            'created_at'           => $time($attempt['recorded_at'] ?? null) ?? now()->toDateTimeString(),
            'updated_at'           => now()->toDateTimeString(),
        ]);

        // The attempt's photos and signature now hang off the attempt itself.
        $roles = [];
        foreach ((array) ($attempt['photos'] ?? []) as $photo) {
            if (!empty($photo['id'])) {
                $roles[$photo['id']] = !empty($photo['safe_place']) ? 'safe_place' : 'evidence';
            }
        }
        if (!empty($attempt['proof']) && !isset($roles[$attempt['proof']])) {
            $roles[$attempt['proof']] = 'signature';
        }
        foreach ($roles as $proofId => $role) {
            $proof = DB::table('proofs')->where('public_id', $proofId)->first(['uuid', 'data']);
            if (!$proof) {
                continue;
            }
            $data = json_decode((string) $proof->data, true);
            $data = is_array($data) ? $data : [];
            DB::table('proofs')->where('uuid', $proof->uuid)->update([
                'subject_uuid' => $uuid,
                'subject_type' => '\\Fleetbase\\FleetOps\\Models\\DeliveryAttempt',
                'data'         => json_encode(array_merge($data, ['attempt_role' => $role])),
            ]);
        }
    }
};
