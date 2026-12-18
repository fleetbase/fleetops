<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Support\Authorization;
use Fleetbase\FleetOps\Support\PageCounts;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * `GET fleet-ops/page-counts`: how many records each Fleet-Ops page lists,
 * cached per company (see PageCounts). A count is only given for a page the
 * user may list; which pages those are is cached per user as well, so a
 * request is one cache read after the first.
 */
class PageCountController extends Controller
{
    /** Seconds a user's listable pages are reused. */
    public const ALLOWED_TTL = 300;

    public function index(Request $request)
    {
        $company = session('company') ?? $request->user()?->company_uuid;
        if (!$company) {
            return response()->json(['counts' => (object) [], 'ttl' => PageCounts::CACHE_TTL]);
        }

        $user    = $request->user();
        $allowed = Cache::remember(
            'fleetops:page-counts:allowed:' . ($user?->uuid ?? 'guest'),
            static::ALLOWED_TTL,
            fn () => array_values(array_filter(array_keys(PageCounts::MODELS), fn (string $model) => Authorization::canAny(PageCounts::permissionFor($model))))
        );

        $counts = PageCounts::allowed(PageCounts::forCompany($company), fn (string $model) => in_array($model, $allowed, true));

        return response()->json(['counts' => (object) $counts, 'ttl' => PageCounts::CACHE_TTL]);
    }
}
