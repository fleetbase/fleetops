<?php

namespace Fleetbase\FleetOps\Http\Resources\v1;

use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\Http\Resources\FleetbaseResource;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Str;

/**
 * A failed delivery attempt, as the driver's app, the console and integrations read it.
 *
 * The shape is the one attempts had while they were kept on the order (`meta.delivery_attempts`),
 * so clients that read that keep working: `waypoint` is the failed stop's place id, `photos` the
 * attempt's own photos and the safe place's, `proof` the proof that delivered it.
 */
class DeliveryAttempt extends FleetbaseResource
{
    public function toArray($request)
    {
        $attempt  = $this->resource;
        $proofs   = $attempt->relationLoaded('proofs') ? $attempt->proofs : $attempt->proofs()->with('file')->get();
        $location = $attempt->location instanceof Point ? ['latitude' => $attempt->location->getLat(), 'longitude' => $attempt->location->getLng()] : null;
        $place    = $attempt->relationLoaded('place') ? $attempt->place : $attempt->place()->first();
        $driver   = $attempt->relationLoaded('driver') ? $attempt->driver : $attempt->driver()->first();

        $photos = $proofs
            ->filter(fn ($proof) => in_array(data_get($proof->data, 'attempt_role', 'evidence'), ['evidence', 'safe_place'], true))
            ->map(fn ($proof) => array_filter([
                'id'         => $proof->public_id,
                'url'        => $proof->file_url,
                'safe_place' => data_get($proof->data, 'attempt_role') === 'safe_place' ? true : null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all();

        $proofId = $attempt->metaValue('proof');
        $proof   = $proofId ? $proofs->firstWhere('public_id', $proofId) : null;

        return [
            'id'              => $attempt->public_id,
            'order'           => $attempt->relationLoaded('order') ? $attempt->order?->public_id : $attempt->order()->value('public_id'),
            'number'          => (int) $attempt->number,
            'waypoint'        => $place?->public_id,
            'waypoint_name'   => $place ? ($place->name ?: $place->street1) : null,
            'reason'          => $attempt->reason,
            'reason_label'    => DeliveryAttempts::REASONS[$attempt->reason] ?? Str::headline((string) $attempt->reason),
            'note'            => $attempt->note,
            'calls'           => array_values((array) ($attempt->calls ?? [])),
            'work_order'      => $attempt->work_order_uuid ? $attempt->workOrder()->value('public_id') : null,
            'photos'          => $photos,
            'location'        => $location,
            'distance_m'      => $attempt->distance_m,
            'occurred_at'     => $attempt->occurred_at,
            'recorded_at'     => $attempt->created_at,
            'driver'          => $driver?->public_id,
            'driver_name'     => $driver?->name,
            'vehicle'         => $attempt->vehicle_uuid ? $attempt->vehicle()->value('public_id') : null,
            'outcome'         => $attempt->outcome,
            'outcome_label'   => $attempt->outcome ? (DeliveryAttempts::OUTCOMES[$attempt->outcome] ?? null) : null,
            'status'          => $attempt->status,
            'decided_by'      => $attempt->decided_by,
            'decide_by'       => $attempt->decide_by,
            'instruction'     => $attempt->instruction ?: null,
            'overridden'      => $attempt->metaValue('overridden'),
            'neighbour'       => $attempt->neighbour_name || $attempt->neighbour_house ? ['name' => $attempt->neighbour_name, 'house' => $attempt->neighbour_house] : null,
            'safe_place'      => $attempt->safe_place,
            'depot'           => $attempt->metaValue('depot'),
            'reschedule_date' => $attempt->rescheduled_for?->toDateString(),
            'reschedule_asked'=> (bool) $attempt->metaValue('reschedule_asked', false),
            'moved'           => $attempt->metaValue('moved'),
            'proof'           => $proofId,
            'proof_url'       => $proof?->file_url,
            'applied_at'      => $attempt->applied_at,
            'returned_at'     => $attempt->returned_at,
            'updated_at'      => $attempt->updated_at,
            'created_at'      => $attempt->created_at,
        ];
    }
}
