<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\File;
use Illuminate\Support\Carbon;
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
 * it is, its title, number, who issued it, and when it ends. This is the same
 * arrangement a driver's own documents use, so no table of its own is needed.
 */
class VehicleDocuments
{
    public const FILE_TYPE = 'vehicle_document';

    /** Amber from this many days before the end date. */
    public const EXPIRING_DAYS = 30;

    /** What a paper says, as the console sends it. */
    public const ATTRIBUTES = ['document_type', 'title', 'number', 'issuer', 'holder', 'issued_at', 'expires_at', 'notes'];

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

    public static function files(Vehicle $vehicle)
    {
        return File::where('subject_uuid', $vehicle->uuid)
            ->where('type', static::FILE_TYPE)
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Every paper the vehicle has, soonest to end first; papers with no end date last.
     */
    public static function forVehicle(Vehicle $vehicle): array
    {
        $documents = static::files($vehicle)->map(fn (File $file) => static::present($file))->values()->all();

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

    /**
     * Counts by where each paper stands, and the paper that ends soonest.
     */
    public static function summary(array $documents): array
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
            'next'     => $next ? ['id' => $next['id'], 'title' => $next['title'], 'type' => $next['type'], 'expires_at' => $next['expires_at'], 'status' => $next['status']] : null,
        ];
    }

    public static function present(File $file): array
    {
        $meta      = (array) $file->meta;
        $type      = static::normalizeType(data_get($meta, 'document_type'));
        $expiresAt = static::date(data_get($meta, 'expires_at'));

        return [
            'id'          => $file->public_id,
            'type'        => $type,
            'title'       => data_get($meta, 'title') ?: ($file->caption ?: static::TYPE_LABELS[$type]),
            'number'      => data_get($meta, 'number') ?: null,
            'issuer'      => data_get($meta, 'issuer') ?: null,
            'holder'      => data_get($meta, 'holder') ?: null,
            'issued_at'   => static::date(data_get($meta, 'issued_at')),
            'expires_at'  => $expiresAt,
            'status'      => static::statusOf($expiresAt),
            'days_left'   => $expiresAt ? (int) Carbon::today()->diffInDays(Carbon::parse($expiresAt)->startOfDay(), false) : null,
            'notes'       => data_get($meta, 'notes') ?: null,
            'updated_at'  => optional($file->updated_at)->toISOString(),
            'created_at'  => optional($file->created_at)->toISOString(),
            'file'        => [
                'id'                => $file->public_id,
                'url'               => $file->url,
                'original_filename' => $file->original_filename,
                'content_type'      => $file->content_type,
                'file_size'         => $file->file_size,
            ],
        ];
    }

    /** `valid`, `expiring` (within 30 days), `expired`, or `no_expiry`. */
    public static function statusOf(?string $expiresAt): string
    {
        if (!$expiresAt) {
            return 'no_expiry';
        }
        $days = Carbon::today()->diffInDays(Carbon::parse($expiresAt)->startOfDay(), false);
        if ($days < 0) {
            return 'expired';
        }

        return $days <= static::EXPIRING_DAYS ? 'expiring' : 'valid';
    }

    /**
     * Writes what a paper says onto its file. `$attributes` may hold
     * document_type, title, number, issuer, holder, issued_at, expires_at, notes;
     * a key that is present but blank clears it.
     *
     * @throws \InvalidArgumentException
     */
    public static function describe(Vehicle $vehicle, File $file, array $attributes): File
    {
        if ($file->subject_uuid !== $vehicle->uuid) {
            $file->subject_uuid = $vehicle->uuid;
            $file->subject_type = Vehicle::class;
        }
        $file->type = static::FILE_TYPE;
        if (!$file->company_uuid) {
            $file->company_uuid = $vehicle->company_uuid;
        }

        $meta = (array) $file->meta;
        if (array_key_exists('document_type', $attributes)) {
            $type = (string) $attributes['document_type'];
            if ($type !== '' && !in_array($type, static::TYPES, true)) {
                throw new \InvalidArgumentException('Choose what kind of paper this is.');
            }
            $meta['document_type'] = static::normalizeType($type);
        }
        foreach (['title' => 120, 'number' => 120, 'issuer' => 120, 'holder' => 120, 'notes' => 1000] as $key => $limit) {
            if (array_key_exists($key, $attributes)) {
                $value      = trim((string) $attributes[$key]);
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

        $file->meta    = $meta;
        $file->caption = data_get($meta, 'title') ?: static::TYPE_LABELS[$meta['document_type']];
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

    protected static function normalizeType($type): string
    {
        return in_array($type, static::TYPES, true) ? $type : 'other';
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
