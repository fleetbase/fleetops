<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Equipment;
use Fleetbase\FleetOps\Models\InspectionItemResult;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Trailer;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Notifications\WorkOrderUpdated;
use Fleetbase\Models\File;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * An order step that raises a work order (Navigator, design section AQ).
 *
 * An activity of an order config can say it raises a work order (`raise_work_order`). Two shapes:
 *
 *   - a step of its own (the activity needs no inspection): the driver raises the work order,
 *     filled in from the check before it, or skips it with a reason;
 *   - on a failed check (the activity also needs an inspection, `require_inspection`): only when
 *     the inspection sent with the step found problems, the driver answers what happens now — a
 *     work order and carry on, a work order and stop (the waypoint goes to the failed-delivery
 *     flow), or fixed on site. Which answers are offered is `work_order_answers`.
 *
 * `work_order_rule` decides whether the step can complete: `raised` (the default) once the work
 * order exists, `fixed` only once it is closed. A skip with a reason, or a fix on site, satisfies
 * either. The config also names a default priority, assignee (a vendor) and the kind of asset the
 * work order is raised against (`work_order_target`: vehicle, trailer or equipment).
 *
 * What the driver answered for a step is kept on the order, under `meta.work_order_steps`, keyed by
 * activity code; the work order itself carries the order, the activity and the inspection in its
 * own `meta`. Nothing here needs a migration.
 */
class WorkOrderSteps
{
    public const META_KEY       = 'work_order_steps';
    public const RULES          = ['raised', 'fixed'];
    public const ANSWERS        = ['carry_on', 'stop', 'fixed_on_site'];
    public const OUTCOMES       = ['raised', 'stopped', 'skipped', 'fixed_on_site'];
    public const PRIORITIES     = ['low', 'medium', 'high', 'critical'];
    public const TARGETS        = ['vehicle', 'trailer', 'equipment'];
    public const SKIP_REASONS   = ['already_reported', 'fixed_on_site', 'nothing_wrong', 'other'];
    public const FIXED_STATUSES = ['closed'];
    /** Work under way, in the console's words for a work order. */
    public const WORKING_STATUSES  = ['in_progress', 'awaiting_parts', 'awaiting_vendor', 'on_hold', 'quality_check'];
    public const ASSIGNED_STATUSES = ['scheduled', 'assigned'];

    /** A value of an activity, whether it is the flow's array or an Activity. */
    protected static function value($activity, string $key, $default = null)
    {
        if ($activity instanceof Activity) {
            return $activity->get($key, $default);
        }

        return data_get($activity, $key, $default);
    }

    /** Whether the activity raises a work order. */
    public static function raises($activity): bool
    {
        return $activity !== null && Utils::isTrue(static::value($activity, 'raise_work_order', false));
    }

    /** Whether the work order is asked for only when the step's check fails (idea B), not as a step of its own (idea A). */
    public static function onFailedCheck($activity): bool
    {
        return static::raises($activity) && Utils::isTrue(static::value($activity, 'require_inspection', false));
    }

    /**
     * The step's work order settings, with their defaults.
     *
     * @return array{rule: string, priority: string, target: string, answers: string[], assignee: ?string, assignee_name: ?string, on_failed_check: bool}
     */
    public static function settings($activity): array
    {
        $rule     = static::value($activity, 'work_order_rule');
        $priority = static::value($activity, 'work_order_priority');
        $target   = static::value($activity, 'work_order_target');
        $answers  = static::value($activity, 'work_order_answers');
        $answers  = is_array($answers) ? array_values(array_intersect(static::ANSWERS, $answers)) : static::ANSWERS;

        return [
            'rule'            => in_array($rule, static::RULES, true) ? $rule : 'raised',
            'priority'        => in_array($priority, static::PRIORITIES, true) ? $priority : 'medium',
            'target'          => in_array($target, static::TARGETS, true) ? $target : 'vehicle',
            'answers'         => $answers ?: static::ANSWERS,
            'assignee'        => is_string(static::value($activity, 'work_order_assignee')) ? static::value($activity, 'work_order_assignee') : null,
            'assignee_name'   => is_string(static::value($activity, 'work_order_assignee_name')) ? static::value($activity, 'work_order_assignee_name') : null,
            'on_failed_check' => static::onFailedCheck($activity),
        ];
    }

    /**
     * What the public order-config resource publishes about the step's work order: enough for the
     * app to ask for it. The assignee goes by name only.
     */
    public static function project(array $activity): array
    {
        if (!static::raises($activity)) {
            return ['raise_work_order' => false];
        }

        $settings = static::settings($activity);

        return [
            'raise_work_order'         => true,
            'work_order_rule'          => $settings['rule'],
            'work_order_priority'      => $settings['priority'],
            'work_order_target'        => $settings['target'],
            'work_order_answers'       => $settings['answers'],
            'work_order_assignee_name' => $settings['assignee_name'],
        ];
    }

    /**
     * The order config's own activity of this code, which is what the rules are read from.
     * `$config` is the config already in hand (the one authorizing a transition); left out, the order's.
     */
    public static function configuredActivity(Order $order, ?string $code, ?OrderConfig $config = null): ?Activity
    {
        if (!$code) {
            return null;
        }

        $config ??= $order->config();

        return $config ? $config->getActivityByCode($code) : null;
    }

    /** Every step answer recorded on the order, keyed by activity code. */
    public static function records(Order $order): array
    {
        $records = $order->getMeta(static::META_KEY, []);

        return is_array($records) ? $records : [];
    }

    public static function record(Order $order, string $code): ?array
    {
        $record = static::records($order)[$code] ?? null;

        return is_array($record) ? $record : null;
    }

    protected static function keep(Order $order, string $code, array $record): void
    {
        $records                = static::records($order);
        $records[$code]         = $record;
        $meta                   = $order->getAllMeta();
        $meta[static::META_KEY] = $records;
        $order->setAttribute('meta', $meta);
        $order->saveQuietly();
    }

    public static function workOrderOf(?array $record): ?WorkOrder
    {
        $uuid = $record['work_order_uuid'] ?? null;

        return $uuid ? WorkOrder::where('uuid', $uuid)->first() : null;
    }

    public static function isFixed(?WorkOrder $workOrder): bool
    {
        return $workOrder !== null && in_array($workOrder->status, static::FIXED_STATUSES, true);
    }

    /** Whether the recorded answer lets the step complete under the rule. */
    public static function satisfies(?array $record, string $rule, ?WorkOrder $workOrder = null): bool
    {
        if (!$record) {
            return false;
        }

        $outcome = $record['outcome'] ?? null;
        if (in_array($outcome, ['skipped', 'fixed_on_site'], true)) {
            return true;
        }

        if ($outcome !== 'raised') {
            return false;
        }

        if ($rule !== 'fixed') {
            return true;
        }

        return static::isFixed($workOrder ?? static::workOrderOf($record));
    }

    /** The submission an update names, within the order's company. */
    public static function findSubmission(Order $order, $inspection): ?InspectionSubmission
    {
        $id = is_array($inspection) ? (data_get($inspection, 'id') ?? data_get($inspection, 'uuid')) : $inspection;
        if (!is_string($id) || trim($id) === '') {
            return null;
        }

        return InspectionSubmission::query()
            ->where('company_uuid', $order->company_uuid)
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    /**
     * Why the step cannot complete for want of its work order, or null when it may.
     *
     * A step that raises one on a failed check only needs it when the inspection sent with the
     * update found problems; a check that passed needs nothing more. `$bypass` lets the console
     * move the order on, as it does past proof and inspections. `$config` is the config deciding
     * the transition, so the rule is read from it rather than looked up again.
     */
    public static function refusal(Order $order, Activity $activity, $inspection = null, bool $bypass = false, ?OrderConfig $config = null): ?string
    {
        if ($bypass) {
            return null;
        }

        $code       = $activity->get('code');
        $configured = static::configuredActivity($order, $code, $config) ?? $activity;
        if (!static::raises($configured)) {
            return null;
        }

        $settings = static::settings($configured);
        if ($settings['on_failed_check']) {
            $submission = static::findSubmission($order, $inspection);
            if (!$submission || !$submission->has_failures) {
                return null;
            }
        }

        $record = static::record($order, (string) $code);
        if (!$record) {
            return $settings['on_failed_check']
                ? 'The check found problems: raise a work order or say they were fixed on site before this step.'
                : 'This step needs a work order raised, or skipped with a reason.';
        }

        if (($record['outcome'] ?? null) === 'stopped') {
            return 'A work order was raised and this waypoint was stopped; it cannot complete.';
        }

        $workOrder = static::workOrderOf($record);
        if (static::satisfies($record, $settings['rule'], $workOrder)) {
            return null;
        }

        return sprintf('This step waits for work order %s to be fixed.', $workOrder?->code ?? '');
    }

    /**
     * Records the driver's answer for a step: raises the work order (or reuses the one the
     * inspection's form raised by itself), or keeps the reason it was skipped or fixed on site.
     * Returns the step as {@see present()} shows it.
     */
    public static function answer(Order $order, ?Driver $driver, array $input, ?string $actorUuid = null): array
    {
        $code       = is_string($input['activity'] ?? null) ? $input['activity'] : null;
        $configured = static::configuredActivity($order, $code);
        if (!$configured || !static::raises($configured)) {
            static::fail('This order has no step "' . ($code ?? '') . '" that raises a work order.', 422);
        }

        $settings = static::settings($configured);
        $outcome  = in_array($input['outcome'] ?? null, static::OUTCOMES, true) ? $input['outcome'] : 'raised';
        if ($settings['on_failed_check']) {
            $allowed = ['carry_on' => 'raised', 'stop' => 'stopped', 'fixed_on_site' => 'fixed_on_site'];
            $offered = array_map(fn ($answer) => $allowed[$answer], $settings['answers']);
            if (!in_array($outcome, $offered, true)) {
                static::fail('This step does not offer that answer to a failed check.', 422);
            }
        } elseif ($outcome === 'stopped') {
            static::fail('Stopping is an answer to a failed check; this step is a work order of its own.', 422);
        }

        $submission = static::findSubmission($order, $input['inspection'] ?? null);
        if (($input['inspection'] ?? null) && (!$submission || !$submission->isForOrder($order))) {
            static::fail('The inspection was not found for this order.', 422);
        }

        $existing = static::record($order, $code);
        $record   = [
            'activity'                   => $code,
            'outcome'                    => $outcome,
            'reason'                     => null,
            'note'                       => null,
            'work_order_uuid'            => null,
            'inspection_submission_uuid' => $submission?->uuid ?? ($existing['inspection_submission_uuid'] ?? null),
            'driver_uuid'                => $driver?->uuid,
            'created_at'                 => now()->toIso8601String(),
        ];

        if (in_array($outcome, ['skipped', 'fixed_on_site'], true)) {
            $reason = $outcome === 'fixed_on_site' ? 'fixed_on_site' : ($input['reason'] ?? null);
            if (!in_array($reason, static::SKIP_REASONS, true)) {
                static::fail('Say why no work order is needed: ' . implode(', ', static::SKIP_REASONS) . '.', 422);
            }
            $note = is_string($input['note'] ?? null) ? Str::limit(trim($input['note']), 1000, '') : null;
            if ($outcome === 'fixed_on_site' && !$note) {
                static::fail('Say what you did to fix it.', 422);
            }
            $record['reason'] = $reason;
            $record['note']   = $note;
            $record['photos'] = static::storePhotos($order, (array) ($input['photos'] ?? []), $driver?->user_uuid ?? $actorUuid, 'order_fix_photo');

            static::keep($order, $code, $record);
            static::log($order, $outcome === 'skipped' ? 'Work order skipped at ' . $code . ': ' . $reason : 'Fixed on site at ' . $code, $record);

            return static::present($order, $code);
        }

        // Raised already (a retry, or carry on after a stop): the same work order, not a second.
        $workOrder = static::workOrderOf($existing) ?? ($submission?->work_order_uuid ? WorkOrder::where('uuid', $submission->work_order_uuid)->first() : null);
        $workOrder = static::fillWorkOrder($order, $driver, $configured, $settings, $input, $submission, $workOrder, $outcome, $actorUuid);

        if ($submission && !$submission->work_order_uuid) {
            $submission->update(['work_order_uuid' => $workOrder->uuid]);
            $submission->failedItemResults()->whereNull('work_order_uuid')->update(['work_order_uuid' => $workOrder->uuid]);
        }

        static::storePhotos($workOrder, (array) ($input['photos'] ?? []), $driver?->user_uuid ?? $actorUuid, 'work_order_photo');

        $record['work_order_uuid'] = $workOrder->uuid;
        static::keep($order, $code, $record);
        static::log($order, 'Work order ' . $workOrder->code . ' raised at ' . $code . ($outcome === 'stopped' ? ', waypoint stopped' : ''), $record);

        return static::present($order, $code);
    }

    protected static function fillWorkOrder(Order $order, ?Driver $driver, Activity $configured, array $settings, array $input, ?InspectionSubmission $submission, ?WorkOrder $workOrder, string $outcome, ?string $actorUuid): WorkOrder
    {
        $failed  = $submission ? $submission->failedItemResults()->get() : collect();
        $subject = is_string($input['subject'] ?? null) && trim($input['subject']) !== '' ? Str::limit(trim($input['subject']), 250, '') : null;
        $subject = $subject ?? ($failed->first()?->label ? Str::limit($failed->pluck('label')->filter()->implode(', '), 250, '') : null);
        if (!$subject) {
            static::fail('Say what needs fixing (subject).', 422);
        }

        $priority = in_array($input['priority'] ?? null, static::PRIORITIES, true) ? $input['priority'] : $settings['priority'];
        $dueAt    = null;
        if (!empty($input['due_at'])) {
            try {
                $dueAt = Carbon::parse($input['due_at']);
            } catch (\Throwable $e) {
                static::fail('due_at is not a date.', 422);
            }
        }

        [$targetType, $targetUuid]     = static::resolveTarget($order, $driver, $settings, $input, $submission);
        [$assigneeType, $assigneeUuid] = static::resolveAssignee($order, $settings);

        $meta = array_filter([
            'source'                     => 'order_step',
            'order_uuid'                 => $order->uuid,
            'order_id'                   => $order->public_id,
            'activity'                   => $configured->get('code'),
            'activity_status'            => $configured->get('status'),
            'outcome'                    => $outcome,
            'inspection_submission_uuid' => $submission?->uuid,
            'inspection_submission_id'   => $submission?->public_id,
            'issue_uuid'                 => $submission?->issue_uuid,
            'raised_by_driver_uuid'      => $driver?->uuid,
            'raised_by_driver_id'        => $driver?->public_id,
        ], fn ($value) => $value !== null && $value !== '');

        $checklist = $failed->map(fn (InspectionItemResult $item) => [
            'title'     => $item->label,
            'required'  => true,
            'completed' => false,
            'source'    => 'inspection',
            'item_key'  => $item->item_key,
            'severity'  => $item->severity,
            'notes'     => $item->comments,
        ])->values()->all();

        $attributes = [
            'subject'      => $subject,
            'instructions' => is_string($input['instructions'] ?? null) ? Str::limit(trim($input['instructions']), 5000, '') : null,
            'priority'     => $priority,
            'due_at'       => $dueAt,
        ];

        if ($workOrder) {
            $workOrder->fill(array_filter($attributes, fn ($value) => $value !== null));
            $workOrder->meta = array_merge(is_array($workOrder->meta) ? $workOrder->meta : [], $meta);
            if (!$workOrder->target_uuid && $targetUuid) {
                $workOrder->target_type = $targetType;
                $workOrder->target_uuid = $targetUuid;
            }
            if (!$workOrder->assignee_uuid && $assigneeUuid) {
                $workOrder->assignee_type = $assigneeType;
                $workOrder->assignee_uuid = $assigneeUuid;
            }
            $workOrder->save();

            return $workOrder;
        }

        return WorkOrder::create(array_merge($attributes, [
            'company_uuid'    => $order->company_uuid,
            'category'        => $submission ? 'failed_inspection' : 'general_repair',
            'status'          => $assigneeUuid ? 'assigned' : 'open',
            'target_type'     => $targetType,
            'target_uuid'     => $targetUuid,
            'assignee_type'   => $assigneeType,
            'assignee_uuid'   => $assigneeUuid,
            'opened_at'       => now(),
            'checklist'       => $checklist ?: null,
            'created_by_uuid' => $driver?->user_uuid ?? $actorUuid,
            'meta'            => $meta,
        ]));
    }

    /**
     * The asset the work order is raised against: the one sent (`target`, a public id of the
     * step's asset type), else what the step's asset type points at — the inspected vehicle or the
     * driver's, or the trailer hitched to it. Equipment has to be named.
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected static function resolveTarget(Order $order, ?Driver $driver, array $settings, array $input, ?InspectionSubmission $submission): array
    {
        $type  = in_array($input['target_type'] ?? null, static::TARGETS, true) ? $input['target_type'] : $settings['target'];
        $class = ['vehicle' => Vehicle::class, 'trailer' => Trailer::class, 'equipment' => Equipment::class][$type];
        $named = $input['target'] ?? null;

        if (is_string($named) && $named !== '') {
            $uuid = $class::where('company_uuid', $order->company_uuid)
                ->where(fn ($query) => $query->where('public_id', $named)->orWhere('uuid', $named))
                ->value('uuid');
            if (!$uuid) {
                static::fail(Str::headline($type) . ' ' . $named . ' was not found.', 422);
            }

            return [$class, $uuid];
        }

        if ($type === 'vehicle') {
            $uuid = $submission?->vehicle_uuid ?? $driver?->vehicle_uuid ?? $order->vehicle_assigned_uuid;

            return $uuid ? [Vehicle::class, $uuid] : [null, null];
        }

        if ($type === 'trailer') {
            $vehicleUuid = $driver?->vehicle_uuid ?? $order->vehicle_assigned_uuid;
            $vehicle     = $vehicleUuid ? Vehicle::where('uuid', $vehicleUuid)->first() : null;
            $uuid        = $vehicle ? $vehicle->currentTrailers()->value('trailers.uuid') : null;

            return $uuid ? [Trailer::class, $uuid] : [null, null];
        }

        return [null, null];
    }

    /** @return array{0: ?string, 1: ?string} */
    protected static function resolveAssignee(Order $order, array $settings): array
    {
        $id = $settings['assignee'];
        if (!$id) {
            return [null, null];
        }

        $uuid = Vendor::where('company_uuid', $order->company_uuid)
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->value('uuid');

        return $uuid ? [Vendor::class, $uuid] : [null, null];
    }

    /**
     * Stores base64 photos sent with the answer on the record (the work order, or the order for a
     * fix on site). At most five; anything that is not an image is skipped.
     *
     * @return string[] the stored files' public ids
     */
    protected static function storePhotos($subject, array $photos, ?string $uploaderUuid, string $type): array
    {
        $stored = [];
        foreach (array_slice(array_values(array_filter($photos, 'is_string')), 0, 5) as $photo) {
            try {
                $data        = $photo;
                $contentType = null;
                if (preg_match('/^data:(?<type>[^;]+);base64,(?<data>.+)$/s', $photo, $matches)) {
                    $contentType = $matches['type'];
                    $data        = $matches['data'];
                }
                $data        = (string) preg_replace('/\s+/', '', $data);
                $contentType = $contentType ?? InspectionFileStore::sniffContentType($data);
                if (!Str::startsWith($contentType, 'image/')) {
                    continue;
                }

                $extension = Str::after($contentType, 'image/') === 'png' ? 'png' : 'jpg';
                $folder    = $subject instanceof WorkOrder ? 'work-orders/' : 'orders/';
                $file      = File::createFromBase64($data, Str::lower(Str::random(20)) . '.' . $extension, $folder . $subject->uuid, $type, $contentType);
                if (!$file instanceof File) {
                    continue;
                }

                $file->company_uuid  = $subject->company_uuid;
                $file->uploader_uuid = $uploaderUuid ?? $file->uploader_uuid;
                $file->setSubject($subject, $type);
                $stored[] = $file->public_id;
            } catch (\Throwable $e) {
                Log::warning('Unable to store a photo sent with a work order step', ['subject' => $subject->public_id ?? null, 'error' => $e->getMessage()]);
            }
        }

        return $stored;
    }

    /** The answer, and so the step, on the order's activity log: dispatch reads it with the order. */
    protected static function log(Order $order, string $message, array $record): void
    {
        try {
            activity('order_work_order_step')->performedOn($order)->withProperties($record)->log($message);
        } catch (\Throwable $e) {
            // The log is for reading; the answer is already kept.
        }
    }

    protected static function fail(string $message, int $status): void
    {
        throw new HttpResponseException(response()->apiError($message, $status));
    }

    /**
     * A step as the app reads it: the answer, whether it lets the step complete under the rule,
     * and the work order with its track.
     */
    public static function present(Order $order, string $code): ?array
    {
        $record = static::record($order, $code);
        if (!$record) {
            return null;
        }

        $configured = static::configuredActivity($order, $code);
        $settings   = $configured ? static::settings($configured) : static::settings([]);
        $workOrder  = static::workOrderOf($record);

        return [
            'activity'        => $code,
            'activity_status' => $configured?->get('status'),
            'outcome'         => $record['outcome'] ?? null,
            'reason'          => $record['reason'] ?? null,
            'note'            => $record['note'] ?? null,
            'rule'            => $settings['rule'],
            'satisfied'       => static::satisfies($record, $settings['rule'], $workOrder),
            'inspection'      => ($uuid = $record['inspection_submission_uuid'] ?? null) ? InspectionSubmission::where('uuid', $uuid)->value('public_id') : null,
            'created_at'      => $record['created_at'] ?? null,
            'work_order'      => $workOrder ? static::presentWorkOrder($workOrder) : null,
        ];
    }

    /** Every step of the order that has an answer, in the order they were answered. */
    public static function presentAll(Order $order): array
    {
        $steps = [];
        foreach (array_keys(static::records($order)) as $code) {
            $step = static::present($order, (string) $code);
            if ($step) {
                $steps[] = $step;
            }
        }
        usort($steps, fn ($a, $b) => strcmp((string) $a['created_at'], (string) $b['created_at']));

        return $steps;
    }

    public static function presentWorkOrder(WorkOrder $workOrder): array
    {
        $workOrder->loadMissing(['target', 'assignee']);
        $target = $workOrder->target;

        return [
            'id'            => $workOrder->public_id,
            'code'          => $workOrder->code,
            'subject'       => $workOrder->subject,
            'instructions'  => $workOrder->instructions,
            'status'        => $workOrder->status,
            'priority'      => $workOrder->priority,
            'due_at'        => $workOrder->due_at?->toIso8601String(),
            'opened_at'     => $workOrder->opened_at?->toIso8601String(),
            'closed_at'     => $workOrder->closed_at?->toIso8601String(),
            'created_at'    => $workOrder->created_at?->toIso8601String(),
            'is_fixed'      => static::isFixed($workOrder),
            'target'        => $target ? [
                'id'           => $target->public_id ?? null,
                'type'         => Str::kebab(class_basename($workOrder->target_type ?? '')),
                'name'         => $workOrder->target_name,
                'plate_number' => $target->plate_number ?? null,
            ] : null,
            'assignee_name' => $workOrder->assignee_name,
            'track'         => static::track($workOrder),
            'photos'        => static::photos($workOrder),
        ];
    }

    /**
     * Raised, Assigned, In progress, Fixed: each with whether it has been reached and when, from
     * the work order's own activity log where it says so. A canceled work order says that instead.
     */
    public static function track(WorkOrder $workOrder): array
    {
        $status   = (string) $workOrder->status;
        $fixed    = in_array($status, static::FIXED_STATUSES, true);
        $working  = $fixed || in_array($status, static::WORKING_STATUSES, true);
        $assigned = $working || $workOrder->assignee_uuid || in_array($status, static::ASSIGNED_STATUSES, true);

        $assignedAt = null;
        $workingAt  = null;
        try {
            $logs = \Spatie\Activitylog\Models\Activity::query()
                ->where('subject_type', WorkOrder::class)
                ->where('subject_id', $workOrder->uuid)
                ->orderBy('created_at')
                ->get(['properties', 'created_at']);
            foreach ($logs as $log) {
                $attributes = (array) data_get($log->properties, 'attributes', []);
                if (!$assignedAt && (!empty($attributes['assignee_uuid']) || in_array($attributes['status'] ?? null, static::ASSIGNED_STATUSES, true))) {
                    $assignedAt = $log->created_at;
                }
                if (!$workingAt && in_array($attributes['status'] ?? null, static::WORKING_STATUSES, true)) {
                    $workingAt = $log->created_at;
                }
            }
        } catch (\Throwable $e) {
            // The track still says where it stands without times.
        }

        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return [
            ['key' => 'raised', 'done' => true, 'at' => $iso($workOrder->created_at)],
            ['key' => 'assigned', 'done' => (bool) $assigned, 'at' => $assigned ? $iso($assignedAt ?? ($workOrder->assignee_uuid ? $workOrder->created_at : null)) : null, 'name' => $workOrder->assignee_name],
            ['key' => 'in_progress', 'done' => $working, 'at' => $working ? $iso($workingAt) : null, 'status' => $working && !$fixed ? $status : null],
            ['key' => 'fixed', 'done' => $fixed, 'at' => $fixed ? $iso($workOrder->closed_at) : null, 'due_at' => $iso($workOrder->due_at), 'canceled' => $status === 'canceled'],
        ];
    }

    /** The work order's photos, then the failed check's: what the driver sent, and what the check found. */
    public static function photos(WorkOrder $workOrder): array
    {
        $files          = File::where('subject_uuid', $workOrder->uuid)->where('content_type', 'like', 'image/%')->orderBy('created_at')->get();
        $submissionUuid = data_get($workOrder->meta, 'inspection_submission_uuid');
        if ($submissionUuid) {
            $files = $files->concat(File::where('subject_uuid', $submissionUuid)->where('content_type', 'like', 'image/%')->where('type', '!=', 'inspection_signature')->orderBy('created_at')->get());
        }

        return $files->take(12)->map(fn (File $file) => ['id' => $file->public_id, 'url' => $file->url, 'from' => $file->subject_uuid === $workOrder->uuid ? 'work_order' : 'inspection'])->values()->all();
    }

    /** The orders' work orders a driver may read: those raised on one of their orders. */
    public static function isOnDriversOrder(WorkOrder $workOrder, Driver $driver): bool
    {
        $orderUuid = data_get($workOrder->meta, 'order_uuid');

        return $orderUuid && Order::where('uuid', $orderUuid)->where('driver_assigned_uuid', $driver->uuid)->exists();
    }

    /**
     * Tells the driver of the order a work order was raised from that it moved: assigned, started,
     * fixed or canceled (a push, and `work_order.updated` on their socket channel), so the app's
     * track and the step's rule follow it. Changes the driver made themselves send nothing.
     */
    public static function notifyChanged(WorkOrder $workOrder): void
    {
        if (data_get($workOrder->meta, 'source') !== 'order_step' || !($workOrder->wasChanged('status') || $workOrder->wasChanged('assignee_uuid'))) {
            return;
        }

        try {
            $order  = ($uuid = data_get($workOrder->meta, 'order_uuid')) ? Order::withoutGlobalScopes()->where('uuid', $uuid)->first() : null;
            $driver = $order?->driver_assigned_uuid ? Driver::withoutGlobalScopes()->where('uuid', $order->driver_assigned_uuid)->first() : null;
            $driver = $driver ?? (($raiser = data_get($workOrder->meta, 'raised_by_driver_uuid')) ? Driver::withoutGlobalScopes()->where('uuid', $raiser)->first() : null);
            if (!$driver) {
                return;
            }

            $actor = session('user');
            if (is_string($actor) && $actor === $driver->user_uuid) {
                return;
            }

            $driver->notify(new WorkOrderUpdated($driver, $workOrder, $order, $workOrder->getOriginal('status')));
        } catch (\Throwable $e) {
            Log::warning('Unable to notify the driver of a work order update', ['work_order' => $workOrder->public_id, 'error' => $e->getMessage()]);
        }
    }
}
