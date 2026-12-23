<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Support\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Service class to manage caching for LiveController endpoints.
 *
 * Entries hold what the endpoint answers (arrays, never resources or models),
 * so a hit is one cache read with no queries. They are keyed by company,
 * database connection (live or sandbox) and endpoint version; a write retires
 * them by advancing the version of the written record's company, so writes
 * from queue workers and telemetry ingest, which have no session company,
 * retire the right company's entries. Entries carry no tags and are never
 * flushed; retired keys expire with their TTL.
 */
class LiveCacheService
{
    /**
     * Default cache TTL in seconds (30 seconds).
     */
    public const DEFAULT_TTL = 30;

    /**
     * Every live endpoint, for invalidating all of them.
     */
    public const ENDPOINTS = ['orders', 'routes', 'coordinates', 'drivers', 'vehicles', 'places', 'operations-monitor'];

    /**
     * Generate a cache key for a specific endpoint and parameters.
     * Includes version number for automatic invalidation.
     *
     * @param string      $endpoint The endpoint name (e.g., 'orders', 'drivers')
     * @param array       $params   Request parameters to include in the key
     * @param string|null $company  The company (default: the session's)
     *
     * @return string The generated cache key with version
     */
    public static function getCacheKey(string $endpoint, array $params = [], ?string $company = null): string
    {
        $company ??= session('company');

        $version    = static::getVersion($endpoint, $company);
        $connection = static::connectionName();
        $paramsHash = md5(json_encode($params));

        return "live:{$company}:{$connection}:{$endpoint}:v{$version}:{$paramsHash}";
    }

    /**
     * The database connection live queries read, which tells live from sandbox data.
     */
    public static function connectionName(): string
    {
        return (string) (config('fleetbase.connection.db') ?? config('database.default') ?? 'default');
    }

    /**
     * Get the current version number for an endpoint.
     *
     * @param string      $endpoint The endpoint name
     * @param string|null $company  The company (default: the session's)
     *
     * @return int The current version number
     */
    public static function getVersion(string $endpoint, ?string $company = null): int
    {
        $company ??= session('company');

        return (int) Cache::get(static::versionKey($endpoint, $company), 0);
    }

    /**
     * Increment the version number for an endpoint to invalidate all caches.
     *
     * @param string      $endpoint The endpoint name
     * @param string|null $company  The company (default: the session's)
     *
     * @return int The new version number
     */
    public static function incrementVersion(string $endpoint, ?string $company = null): int
    {
        $company ??= session('company');

        return (int) Cache::increment(static::versionKey($endpoint, $company));
    }

    /**
     * Invalidate cache for a specific endpoint or all live endpoints.
     *
     * @param string|null $endpoint The endpoint to invalidate, or null for all
     * @param string|null $company  The company whose entries to retire (default: the session's);
     *                              pass the written record's company
     */
    public static function invalidate(?string $endpoint = null, ?string $company = null): void
    {
        static::invalidateMultiple($endpoint ? [$endpoint] : static::ENDPOINTS, $company);
    }

    /**
     * Invalidate multiple endpoints at once.
     *
     * @param array       $endpoints Array of endpoint names to invalidate
     * @param string|null $company   The company whose entries to retire (default: the session's);
     *                               pass the written record's company
     */
    public static function invalidateMultiple(array $endpoints, ?string $company = null): void
    {
        $company ??= session('company');

        if (!$company) {
            return;
        }

        try {
            foreach ($endpoints as $endpoint) {
                static::incrementVersion($endpoint, $company);
            }
        } catch (\Throwable $e) {
            // A cache outage must not fail the write; entries expire within the TTL
            report($e);
        }
    }

    /**
     * Remember an endpoint's answer for the session's company.
     *
     * The callback must return plain data (arrays, scalars), never resources or
     * models. When the user has authorization directives on any of
     * `$permissions`, the answer is narrowed to that user, and the key knows only
     * the company, so it is computed without the cache.
     *
     * @param string   $endpoint    The endpoint name
     * @param array    $params      Request parameters
     * @param \Closure $callback    The callback to execute if cache miss
     * @param int|null $ttl         Time to live in seconds (default: 30)
     * @param string[] $permissions The permissions whose directives the callback applies
     *
     * @return mixed The cached or freshly computed value
     */
    public static function remember(string $endpoint, array $params, \Closure $callback, ?int $ttl = null, array $permissions = [])
    {
        if ($permissions && Auth::getDirectivesForPermissions($permissions)->isNotEmpty()) {
            return $callback();
        }

        $cacheKey = static::getCacheKey($endpoint, $params);
        $ttl      = $ttl ?? static::DEFAULT_TTL;

        return Cache::remember($cacheKey, $ttl, $callback);
    }

    protected static function versionKey(string $endpoint, ?string $company): string
    {
        return "live:{$company}:{$endpoint}:version";
    }
}
