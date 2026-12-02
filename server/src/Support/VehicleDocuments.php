<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\File;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A vehicle's papers: its insurance certificate, registration, roadworthiness
 * test, operator licence, permits.
 *
 * The organization keeps them; the driver of the vehicle reads them (the
 * Navigator app shows them, and holds them on the phone to show at the
 * roadside). Drivers do not upload them.
 *
 * Each paper is a core `File` whose subject is the vehicle, of type
 * `vehicle_document`, with what the paper says in `meta`: which kind of paper
 * it is (`kind_id`, one of the organisation's kinds, see VehiclePaperKinds),
 * its title, number, who issued it, and when it ends. This is the same
 * arrangement a driver's own documents use, so no table of its own is needed.
 *
 * Renewing a paper files a new one that `replaces` the old: once the new one
 * has started, the old one is kept as history and is no longer current.
 */
class VehicleDocuments
{
    public const FILE_TYPE = 'vehicle_document';

    /** Amber from this many days before the end date, unless the kind says otherwise. */
    public const EXPIRING_DAYS = 30;

    /** What a paper says, as the console sends it. */
    public const ATTRIBUTES = ['kind_id', 'document_type', 'replaces', 'title', 'number', 'issuer', 'holder', 'issued_at', 'expires_at', 'notes'];

    /** The old fixed types, still read from old papers and still sent as `type`. */
    public const TYPES = ['insurance', 'registration', 'roadworthiness', 'operator_licence', 'permit', 'tax', 'other'];

    public const TYPE_LABELS = [
        'insurance'        => 'Insurance certificate',
        'registration'     => 'Registration',
        'roadworthiness'   => 'Roadworthiness certificate',
        'operator_licence' => 'Operator licence',
        'permit'           => 'Permit',
        'tax'              => 'Road tax',
        'other'            => 'Document',
    ];

    /** Worst first. A paper with no end date is in order. */
    public const STATUS_RANK = ['expired' => 0, 'missing' => 1, 'expiring' => 2, 'valid' => 3, 'no_expiry' => 3];

    public const OVERVIEW_FILTERS = ['all', 'ended', 'missing', 'ending', 'attention', 'valid'];

    public static function files(Vehicle $vehicle)
    {
        return File::where('subject_uuid', $vehicle->uuid)
            ->where('type', static::FILE_TYPE)
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Every current paper the vehicle has, soonest to end first; papers with no end date last.
     */
    public static function forVehicle(Vehicle $vehicle): array
    {
        return static::sheet($vehicle)['documents'];
    }

    /**
     * Everything about a vehicle's papers:
     *
     *   documents  every current paper, soonest to end first
     *   slots      one per kind the vehicle needs, in kind order: `{ kind, status, paper, next }`,
     *              status `missing` when no paper is on file; `next` is a renewal that has not started yet
     *   other      current papers that fill no slot
     *   history    papers a renewal replaced, latest end first
     *   kinds      the organisation's kinds; `configured` whether it has saved them
     *   summary    counts, and the paper that ends next
     *
     * `$settings` and `$files` when the caller has already read them.
     */
    public static function sheet(Vehicle $vehicle, ?array $settings = null, ?Collection $files = null): array
    {
        $settings ??= VehiclePaperKinds::settings((string) $vehicle->company_uuid);
        $kinds  = $settings['kinds'];
        $papers = ($files ?? static::files($vehicle))->map(fn (File $file) => static::present($file, $kinds))->values()->all();
        $ids    = array_column($papers, 'id');

        // A paper renewed by one that has started is history; a renewal that starts later waits beside it.
        $history  = [];
        $upcoming = [];
        foreach ($papers as $paper) {
            $old = $paper['replaces'];
            if ($old && $old !== $paper['id'] && in_array($old, $ids, true)) {
                if (static::started($paper)) {
                    $history[$old] = true;
                } else {
                    $upcoming[$paper['id']] = $old;
                }
            }
        }

        $documents = static::sorted(array_values(array_filter($papers, fn (array $paper) => !isset($history[$paper['id']]))));
        $slots     = [];
        $slotted   = [];
        foreach (VehiclePaperKinds::neededFor($kinds, $vehicle->type) as $kind) {
            $paper = static::best(array_filter($documents, fn (array $p) => $p['kind_id'] === $kind['id'] && !isset($upcoming[$p['id']])));
            $next  = null;
            foreach ($documents as $document) {
                if ($paper && ($upcoming[$document['id']] ?? null) === $paper['id']) {
                    $next = $document;
                }
            }
            $slots[] = ['kind' => static::kindSummary($kind), 'status' => $paper['status'] ?? 'missing', 'paper' => $paper, 'next' => $next];
            foreach ([$paper, $next] as $filled) {
                if ($filled) {
                    $slotted[$filled['id']] = true;
                }
            }
        }

        $replaced = array_values(array_filter($papers, fn (array $paper) => isset($history[$paper['id']])));
        usort($replaced, fn (array $a, array $b) => strcmp((string) $b['expires_at'], (string) $a['expires_at']));

        return [
            'documents'  => $documents,
            'slots'      => $slots,
            'other'      => array_values(array_filter($documents, fn (array $paper) => !isset($slotted[$paper['id']]))),
            'history'    => $replaced,
            'kinds'      => $kinds,
            'configured' => $settings['configured'],
            'summary'    => static::summary($documents, $slots),
        ];
    }

    /**
     * What the Navigator app reads: the current papers the driver carries (no
     * office-only papers, no history, no renewal that has not started), and the
     * needed kinds the driver carries that have no paper on file.
     */
    public static function forDriver(Vehicle $vehicle): array
    {
        $sheet      = static::sheet($vehicle);
        $officeOnly = array_column(array_filter($sheet['kinds'], fn (array $kind) => !$kind['driver_carries']), 'id');
        $waiting    = array_column(array_filter(array_column($sheet['slots'], 'next')), 'id');
        $documents  = array_values(array_filter($sheet['documents'], fn (array $paper) => !in_array($paper['kind_id'], $officeOnly, true) && !in_array($paper['id'], $waiting, true)));
        $carried    = array_values(array_filter($sheet['slots'], fn (array $slot) => $slot['kind']['driver_carries']));
        $missing    = [];
        foreach ($carried as $slot) {
            if ($slot['status'] === 'missing') {
                $missing[] = ['kind_id' => $slot['kind']['id'], 'name' => $slot['kind']['name']];
            }
        }

        return ['documents' => $documents, 'summary' => static::summary($documents, $carried), 'missing' => $missing];
    }

    /**
     * Counts by where each paper stands, the needed papers missing, and the paper that ends soonest.
     */
    public static function summary(array $documents, array $slots = []): array
    {
        $count = fn (string $status) => count(array_filter($documents, fn ($d) => $d['status'] === $status));
        $next  = null;
        foreach ($documents as $document) {
            if ($document['expires_at'] && (!$next || $document['expires_at'] < $next['expires_at'])) {
                $next = $document;
            }
        }

        return [
            'total'    => count($documents),
            'expired'  => $count('expired'),
            'expiring' => $count('expiring'),
            'missing'  => count(array_filter($slots, fn ($slot) => $slot['status'] === 'missing')),
            'next'     => $next ? ['id' => $next['id'], 'title' => $next['title'], 'type' => $next['type'], 'expires_at' => $next['expires_at'], 'status' => $next['status']] : null,
        ];
    }

    /**
     * Every vehicle of the organisation with its papers: `{ vehicle, files, sheet }`,
     * `files` keyed by public id. Two queries for the whole fleet.
     */
    public static function fleet(string $companyUuid, ?array $settings = null): array
    {
        $settings ??= VehiclePaperKinds::settings($companyUuid);
        $files = File::where('company_uuid', $companyUuid)->where('type', static::FILE_TYPE)->orderBy('created_at')->get()->groupBy('subject_uuid');

        return Vehicle::where('company_uuid', $companyUuid)->orderBy('created_at')->get()
            ->map(function (Vehicle $vehicle) use ($files, $settings) {
                $own = $files->get($vehicle->uuid, collect());

                return ['vehicle' => $vehicle, 'files' => $own->keyBy('public_id'), 'sheet' => static::sheet($vehicle, $settings, $own->values())];
            })
            ->all();
    }

    /**
     * The fleet page: every vehicle against the kinds some vehicle needs, worst
     * first (ended, missing, ending, then in order), then by the soonest end date.
     *
     * `$filter`: all, ended, missing, ending (a vehicle with at least one paper so),
     * attention (any of those) or valid (everything in order). `$query` matches the
     * name, plate number, type or ids. Counts are of papers (ended, missing, ending)
     * and of vehicles (valid: every paper in order; attention), over the whole fleet.
     */
    public static function overview(string $companyUuid, ?string $filter = 'all', ?string $query = null, int $page = 1, int $limit = 25): array
    {
        $settings = VehiclePaperKinds::settings($companyUuid);
        $kinds    = array_values(array_filter($settings['kinds'], fn (array $kind) => $kind['needed_by'] !== 'none'));
        $rows     = array_map(fn (array $entry) => static::row($entry, $kinds), static::fleet($companyUuid, $settings));
        $counts   = static::counts($rows);

        $filter = in_array($filter, static::OVERVIEW_FILTERS, true) ? $filter : 'all';
        $needle = mb_strtolower(trim((string) $query));
        $rows   = array_values(array_filter($rows, function (array $row) use ($filter, $needle) {
            $statuses = array_column($row['cells'], 'status');
            $matches  = match ($filter) {
                'ended'     => in_array('expired', $statuses, true),
                'missing'   => in_array('missing', $statuses, true),
                'ending'    => in_array('expiring', $statuses, true),
                'attention' => $row['worst'] !== 'valid',
                'valid'     => $row['worst'] === 'valid',
                default     => true,
            };
            $haystack = mb_strtolower(implode(' ', [$row['name'], $row['plate_number'], $row['type'], $row['public_id'], $row['internal_id']]));

            return $matches && ($needle === '' || str_contains($haystack, $needle));
        }));

        usort($rows, function (array $a, array $b) {
            $rank = static::STATUS_RANK[$a['worst']] <=> static::STATUS_RANK[$b['worst']];
            if ($rank !== 0) {
                return $rank;
            }
            if ($a['soonest'] !== $b['soonest']) {
                return $a['soonest'] === null ? 1 : ($b['soonest'] === null ? -1 : strcmp($a['soonest'], $b['soonest']));
            }

            return strcmp((string) $a['name'], (string) $b['name']);
        });

        $limit = max(1, min(100, $limit));
        $page  = max(1, $page);
        $total = count($rows);
        $rows  = array_map(function (array $row) {
            $row['cells'] = (object) $row['cells'];
            unset($row['soonest'], $row['internal_id']);

            return $row;
        }, array_slice($rows, ($page - 1) * $limit, $limit));

        return [
            'kinds'      => array_map(fn (array $kind) => static::kindSummary($kind), $kinds),
            'vehicles'   => $rows,
            'counts'     => $counts,
            'configured' => $settings['configured'],
            'meta'       => ['total' => $total, 'page' => $page, 'limit' => $limit, 'last_page' => max(1, (int) ceil($total / $limit))],
        ];
    }

    /** Ended and missing papers across the fleet: the sidebar's count. */
    public static function attentionCount(string $companyUuid): int
    {
        $counts = static::overview($companyUuid, 'all', null, 1, 1)['counts'];

        return $counts['ended'] + $counts['missing'];
    }

    /**
     * Every ended, missing and ending needed paper across the fleet, worst first, then
     * soonest to end: `{ status, kind_name, vehicle, vehicle_id, plate_number, expires_at, days_left }`.
     */
    public static function problems(array $fleet): array
    {
        $problems = [];
        foreach ($fleet as $entry) {
            foreach ($entry['sheet']['slots'] as $slot) {
                if (in_array($slot['status'], ['expired', 'missing', 'expiring'], true)) {
                    $problems[] = [
                        'status'       => $slot['status'],
                        'kind_name'    => $slot['kind']['name'],
                        'vehicle'      => $entry['vehicle']->display_name,
                        'vehicle_id'   => $entry['vehicle']->public_id,
                        'plate_number' => $entry['vehicle']->plate_number,
                        'expires_at'   => $slot['paper']['expires_at'] ?? null,
                        'days_left'    => $slot['paper']['days_left'] ?? null,
                    ];
                }
            }
        }
        usort($problems, fn (array $a, array $b) => (static::STATUS_RANK[$a['status']] <=> static::STATUS_RANK[$b['status']]) ?: strcmp((string) $a['expires_at'], (string) $b['expires_at']));

        return $problems;
    }

    public static function present(File $file, ?array $kinds = null): array
    {
        $kinds ??= VehiclePaperKinds::settings((string) $file->company_uuid)['kinds'];
        $meta      = (array) $file->meta;
        $type      = static::oldType($meta);
        $kind      = VehiclePaperKinds::find($kinds, static::kindIdOf($meta));
        $ends      = $kind['ends'] ?? true;
        $expiresAt = static::date(data_get($meta, 'expires_at'));
        // A paper filed under a kind is called by the kind until it has a title of its own.
        $fallback = !empty($meta['kind_id']) && $kind ? $kind['name'] : ($file->caption ?: ($kind['name'] ?? static::TYPE_LABELS[$type]));
        $title    = data_get($meta, 'title') ?: $fallback;

        return [
            'id'           => $file->public_id,
            'type'         => $type,
            'kind_id'      => static::kindIdOf($meta),
            'kind_name'    => $kind['name'] ?? $title,
            'number_label' => $kind['number_label'] ?? null,
            'title'        => $title,
            'number'       => data_get($meta, 'number') ?: null,
            'issuer'       => data_get($meta, 'issuer') ?: null,
            'holder'       => data_get($meta, 'holder') ?: null,
            'issued_at'    => static::date(data_get($meta, 'issued_at')),
            'expires_at'   => $expiresAt,
            'status'       => static::statusOf($expiresAt, $kind['warn_days'] ?? null, $ends),
            // The app turns a paper amber from this many days out, with no signal too.
            'warn_days'    => $kind['warn_days'] ?? static::EXPIRING_DAYS,
            'days_left'    => $ends && $expiresAt ? (int) Carbon::today()->diffInDays(Carbon::parse($expiresAt)->startOfDay(), false) : null,
            'replaces'     => data_get($meta, 'replaces') ?: null,
            'notes'        => data_get($meta, 'notes') ?: null,
            'updated_at'   => optional($file->updated_at)->toISOString(),
            'created_at'   => optional($file->created_at)->toISOString(),
            'file'         => [
                'id'                => $file->public_id,
                'url'               => $file->url,
                'original_filename' => $file->original_filename,
                'content_type'      => $file->content_type,
                'file_size'         => $file->file_size,
            ],
        ];
    }

    /**
     * `valid`, `expiring` (within `$warnDays`, by default EXPIRING_DAYS), `expired`,
     * or `no_expiry` (no end date, or a kind that does not end).
     */
    public static function statusOf(?string $expiresAt, ?int $warnDays = null, bool $ends = true): string
    {
        if (!$ends || !$expiresAt) {
            return 'no_expiry';
        }
        $days = Carbon::today()->diffInDays(Carbon::parse($expiresAt)->startOfDay(), false);
        if ($days < 0) {
            return 'expired';
        }

        return $days <= ($warnDays ?? static::EXPIRING_DAYS) ? 'expiring' : 'valid';
    }

    /**
     * Writes what a paper says onto its file. `$attributes` may hold kind_id (or,
     * from older clients, document_type), replaces, title, number, issuer, holder,
     * issued_at, expires_at, notes; a key that is present but blank clears it.
     * The paper's kind is written onto it on every save.
     *
     * @throws \InvalidArgumentException
     */
    public static function describe(Vehicle $vehicle, File $file, array $attributes, ?array $kinds = null): File
    {
        $kinds ??= VehiclePaperKinds::settings((string) $vehicle->company_uuid)['kinds'];
        if ($file->subject_uuid !== $vehicle->uuid) {
            $file->subject_uuid = $vehicle->uuid;
            $file->subject_type = Vehicle::class;
        }
        $file->type = static::FILE_TYPE;
        if (!$file->company_uuid) {
            $file->company_uuid = $vehicle->company_uuid;
        }

        $meta      = (array) $file->meta;
        $kindGiven = false;
        if (array_key_exists('document_type', $attributes)) {
            $type = static::text($attributes['document_type']);
            if ($type !== '' && !in_array($type, static::TYPES, true)) {
                throw new \InvalidArgumentException('Choose what kind of paper this is.');
            }
            $meta['document_type'] = static::normalizeType($type);
            $meta['kind_id']       = static::kindForOldType($kinds, $meta['document_type']);
            $kindGiven             = true;
        }
        $kindId = static::text($attributes['kind_id'] ?? null);
        if ($kindId !== '') {
            $kind = VehiclePaperKinds::find($kinds, $kindId);
            if (!$kind) {
                throw new \InvalidArgumentException('Choose what kind of paper this is.');
            }
            $meta['kind_id']       = $kind['id'];
            $meta['document_type'] = static::typeOfKind($kind['id']);
            $kindGiven             = true;
        }
        if (array_key_exists('replaces', $attributes)) {
            $meta['replaces'] = static::renews($vehicle, $file, static::text($attributes['replaces']));
            $replaced         = $meta['replaces'] ? static::find($vehicle, $meta['replaces']) : null;
            // A renewal is the same kind of paper unless it says otherwise.
            if ($replaced && !$kindGiven && empty($meta['kind_id'])) {
                $meta['kind_id']       = static::kindIdOf((array) $replaced->meta);
                $meta['document_type'] = static::oldType((array) $replaced->meta);
            }
        }
        foreach (['title' => 120, 'number' => 120, 'issuer' => 120, 'holder' => 120, 'notes' => 1000] as $key => $limit) {
            if (array_key_exists($key, $attributes)) {
                $value      = static::text($attributes[$key]);
                $meta[$key] = $value === '' ? null : Str::limit($value, $limit, '');
            }
        }
        foreach (['issued_at', 'expires_at'] as $key) {
            if (array_key_exists($key, $attributes)) {
                $value = $attributes[$key];
                if ($value === null || $value === '') {
                    $meta[$key] = null;
                    continue;
                }
                try {
                    $meta[$key] = Carbon::parse($value)->toDateString();
                } catch (\Throwable $e) {
                    throw new \InvalidArgumentException('That is not a date.');
                }
            }
        }
        $meta['document_type'] = static::normalizeType(data_get($meta, 'document_type'));
        $meta['kind_id']       = static::kindIdOf($meta);
        $kind                  = VehiclePaperKinds::find($kinds, $meta['kind_id']);

        $file->meta    = $meta;
        $file->caption = data_get($meta, 'title') ?: ($kind['name'] ?? static::TYPE_LABELS[$meta['document_type']]);
        $file->save();

        return $file;
    }

    public static function find(Vehicle $vehicle, string $id): ?File
    {
        return File::where('subject_uuid', $vehicle->uuid)
            ->where('type', static::FILE_TYPE)
            ->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    /** The paper's kind: `kind_id`, or for an old paper the kind made from its old type. */
    public static function kindIdOf(array $meta): string
    {
        $kindId = $meta['kind_id'] ?? null;

        return is_string($kindId) && $kindId !== '' ? $kindId : VehiclePaperKinds::OLD_TYPE_PREFIX . static::oldType($meta);
    }

    public static function oldType(array $meta): string
    {
        return static::normalizeType(data_get($meta, 'document_type'));
    }

    /**
     * The public id of the paper `$id` names, which this file renews; null for a blank id.
     *
     * @throws \InvalidArgumentException
     */
    protected static function renews(Vehicle $vehicle, File $file, string $id): ?string
    {
        if ($id === '') {
            return null;
        }
        $replaced = static::find($vehicle, $id);
        if (!$replaced) {
            throw new \InvalidArgumentException('The paper this renews is not on this vehicle.');
        }
        // Not itself, and not a paper that (through its own renewals) renewed this one.
        for ($step = $replaced, $hops = 0; $step && $hops < 50; $hops++) {
            if ($step->uuid === $file->uuid) {
                throw new \InvalidArgumentException('A paper cannot renew itself, or a paper that renewed it.');
            }
            $before = data_get($step->meta, 'replaces');
            $step   = $before ? static::find($vehicle, $before) : null;
        }

        return $replaced->public_id;
    }

    /** A renewal counts from the day it starts; one with no start date counts at once. */
    protected static function started(array $paper): bool
    {
        return !$paper['issued_at'] || $paper['issued_at'] <= Carbon::today()->toDateString();
    }

    /** Of several current papers of one kind, the one that lasts longest (no end date first), then the newest. */
    protected static function best(array $papers): ?array
    {
        usort($papers, function (array $a, array $b) {
            if ($a['expires_at'] !== $b['expires_at']) {
                return $a['expires_at'] === null ? -1 : ($b['expires_at'] === null ? 1 : strcmp($b['expires_at'], $a['expires_at']));
            }

            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });

        return $papers[0] ?? null;
    }

    protected static function sorted(array $documents): array
    {
        usort($documents, function (array $a, array $b) {
            $ea = $a['expires_at'] ?? null;
            $eb = $b['expires_at'] ?? null;
            if ($ea === $eb) {
                return strcmp((string) $a['title'], (string) $b['title']);
            }
            if ($ea === null) {
                return 1;
            }
            if ($eb === null) {
                return -1;
            }

            return strcmp($ea, $eb);
        });

        return $documents;
    }

    /** One vehicle's row on the fleet page; `soonest` and `internal_id` are for sorting and searching only. */
    protected static function row(array $entry, array $kinds): array
    {
        $vehicle = $entry['vehicle'];
        $slots   = [];
        foreach ($entry['sheet']['slots'] as $slot) {
            $slots[$slot['kind']['id']] = $slot;
        }
        $cells   = [];
        $worst   = 'valid';
        $soonest = null;
        foreach ($kinds as $kind) {
            $slot = $slots[$kind['id']] ?? null;
            if (!$slot) {
                $cells[$kind['id']] = ['status' => 'not_needed'];
                continue;
            }
            $paper              = $slot['paper'];
            $cells[$kind['id']] = ['status' => $slot['status'], 'paper_id' => $paper['id'] ?? null, 'expires_at' => $paper['expires_at'] ?? null, 'days_left' => $paper['days_left'] ?? null];
            if (static::STATUS_RANK[$slot['status']] < static::STATUS_RANK[$worst]) {
                $worst = $slot['status'];
            }
            if (($paper['days_left'] ?? null) !== null && ($soonest === null || $paper['expires_at'] < $soonest)) {
                $soonest = $paper['expires_at'];
            }
        }

        return [
            'id'           => $vehicle->uuid,
            'public_id'    => $vehicle->public_id,
            'internal_id'  => $vehicle->internal_id,
            'name'         => $vehicle->display_name,
            'plate_number' => $vehicle->plate_number,
            'type'         => $vehicle->type,
            'worst'        => $worst,
            'cells'        => $cells,
            'soonest'      => $soonest,
        ];
    }

    protected static function counts(array $rows): array
    {
        $cells   = array_merge([], ...array_map(fn (array $row) => array_values($row['cells']), $rows));
        $count   = fn (string $status) => count(array_filter($cells, fn (array $cell) => $cell['status'] === $status));
        $inOrder = count(array_filter($rows, fn (array $row) => $row['worst'] === 'valid'));

        return [
            'ended'          => $count('expired'),
            'missing'        => $count('missing'),
            'ending'         => $count('expiring'),
            'valid'          => $inOrder,
            'attention'      => count($rows) - $inOrder,
            'total_vehicles' => count($rows),
        ];
    }

    protected static function kindSummary(array $kind): array
    {
        return [
            'id'             => $kind['id'],
            'name'           => $kind['name'],
            'number_label'   => $kind['number_label'],
            'ends'           => $kind['ends'],
            'warn_days'      => $kind['warn_days'],
            'driver_carries' => $kind['driver_carries'],
        ];
    }

    /** An old type's kind: the one made from it, else one named as the type was; otherwise the id it would have. */
    protected static function kindForOldType(array $kinds, string $type): string
    {
        $id = VehiclePaperKinds::OLD_TYPE_PREFIX . $type;
        if (VehiclePaperKinds::find($kinds, $id)) {
            return $id;
        }
        foreach ($kinds as $kind) {
            if (mb_strtolower($kind['name']) === mb_strtolower(static::TYPE_LABELS[$type])) {
                return $kind['id'];
            }
        }

        return $id;
    }

    /** The old type a kind was made from, for older clients that read `type`; `other` for a kind made since. */
    protected static function typeOfKind(string $kindId): string
    {
        return static::normalizeType(Str::after($kindId, VehiclePaperKinds::OLD_TYPE_PREFIX));
    }

    protected static function normalizeType($type): string
    {
        return in_array($type, static::TYPES, true) ? $type : 'other';
    }

    protected static function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    protected static function date($value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
