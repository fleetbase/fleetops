<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Support\Authorization;
use Fleetbase\FleetOps\Support\Metrics;
use Fleetbase\FleetOps\Support\Metrics\Registry;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class MetricsController extends Controller
{
    /**
     * Seconds a metrics answer is kept.
     */
    public const CACHE_TTL = 60;

    public function __construct()
    {
        // Not a resource controller, so AuthorizationGuard cannot resolve a permission for it.
        $this->middleware(function ($request, $next) {
            Authorization::authorize('view analytics');

            return $next($request);
        });
    }

    /**
     * Legacy bulk endpoint. Returns a flat map of slug → scalar value for the
     * requested period. Preserved for backward compat; the dashboard widgets
     * now prefer per-slug GET /metrics/{slug}.
     */
    public function all(Request $request)
    {
        $start    = $request->date('start');
        $end      = $request->date('end');
        $discover = $request->inputArray('discover', []);

        try {
            $company = $request->user()->company;
            $data    = $this->remember($request, $company, '*all', fn () => $this->metricsForCompany($company, $start, $end)->with($discover)->get());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }

        return response()->json($data);
    }

    /**
     * Per-metric endpoint backing <Widget::KpiTile>.
     *
     * Accepts:
     *   ?period=7d|30d|90d  OR  ?start=ISO&end=ISO
     *   ?sparkline=true     to include a per-day mini-chart series
     *   ?compare=true       to include period-over-period delta (default: true)
     *
     * Returns: { slug, value, format, currency?, delta_pct?, sparkline? }
     */
    public function show(Request $request, string $slug)
    {
        $class = $this->resolveMetricClass($slug);
        if ($class === null) {
            return response()->json(['error' => "Unknown metric: {$slug}"], 404);
        }

        $company = $request->user()->company;

        return response()->json($this->remember($request, $company, $slug, function () use ($request, $class, $company) {
            [$start, $end] = $this->resolvePeriod($request);

            return $this->computeMetric($request, $class, $company, $start, $end);
        }));
    }

    /**
     * Several metrics in one answer, for widgets that show a row of them.
     *
     * Accepts:
     *   ?slugs=a,b,c    the metrics
     *   ?compare=a      those that also report their change on the period before (default: none)
     *   ?period=        or ?start=&end=, as for a single metric
     *
     * Returns: { metrics: { slug: { slug, value, format, delta_pct?, ... } } }
     */
    public function batch(Request $request)
    {
        $classes = [];
        foreach ($this->slugList($request, 'slugs') as $slug) {
            $class = $this->resolveMetricClass($slug);
            if ($class === null) {
                return response()->json(['error' => "Unknown metric: {$slug}"], 404);
            }
            $classes[$slug] = $class;
        }

        $compare = $this->slugList($request, 'compare');
        $company = $request->user()->company;

        return response()->json($this->remember($request, $company, '*batch', function () use ($request, $classes, $compare, $company) {
            [$start, $end] = $this->resolvePeriod($request);
            $metrics       = [];

            foreach ($classes as $slug => $class) {
                $metrics[$slug] = $this->computeMetric($request, $class, $company, $start, $end, in_array($slug, $compare, true));
            }

            return ['metrics' => $metrics];
        }));
    }

    /** @return array<int, string> the comma separated slugs of a query parameter, each once */
    protected function slugList(Request $request, string $key): array
    {
        $value = $request->input($key);

        return is_string($value) ? array_values(array_unique(array_filter(array_map('trim', explode(',', $value))))) : [];
    }

    /**
     * Compute one metric for the period, with its comparison and sparkline when asked.
     */
    protected function computeMetric(Request $request, string $class, $company, $start, $end, ?bool $compare = null)
    {
        $metric = $this->metricForCompany($class, $company)->between($start, $end);

        if ($compare ?? $request->boolean('compare', true)) {
            $duration     = $end->getTimestamp() - $start->getTimestamp();
            $compareEnd   = (clone $start);
            $compareStart = (clone $start)->modify("-{$duration} seconds");
            $metric->compareTo($compareStart, $compareEnd);
        }

        if ($request->boolean('sparkline')) {
            $buckets = (int) $request->input('sparkline_buckets', 14);
            $metric->withSparkline($buckets, 'day');
        }

        return $metric->get();
    }

    /**
     * Keep a metrics answer for a minute (audit B-12): a dashboard asks for every
     * tile at once, each an aggregate over the company's orders, and reloads ask
     * again. Keyed by company, database connection (live or sandbox), metric and
     * the query options; relative periods (`7d`) move by at most the TTL.
     */
    protected function remember(Request $request, $company, string $slug, \Closure $compute)
    {
        $query = $request->query();
        ksort($query);
        $connection = config('fleetbase.connection.db') ?? config('database.default');
        $key        = 'fleetops:metrics:' . $connection . ':' . data_get($company, 'uuid') . ':' . $slug . ':' . md5(json_encode($query));

        return Cache::remember($key, static::CACHE_TTL, $compute);
    }

    protected function metricsForCompany($company, $start, $end)
    {
        return Metrics::forCompany($company, $start, $end);
    }

    protected function resolveMetricClass(string $slug): ?string
    {
        return Registry::resolve($slug);
    }

    protected function metricForCompany(string $class, $company)
    {
        return $class::forCompany($company);
    }

    /**
     * Parse ?period=today/7d/30d/90d into a [start, end] pair (today runs from midnight), falling back to
     * explicit ?start=&end= ISO dates, then to a 30-day default.
     */
    protected function resolvePeriod(Request $request): array
    {
        $period = $request->string('period')->toString();

        if ($period === 'today') {
            return [Carbon::now()->startOfDay()->toDateTime(), Carbon::now()->toDateTime()];
        }

        if ($period !== '') {
            $days = match ($period) {
                '7d'    => 7,
                '14d'   => 14,
                '30d'   => 30,
                '90d'   => 90,
                '180d'  => 180,
                '365d'  => 365,
                default => null,
            };

            if ($days !== null) {
                $end   = Carbon::now()->toDateTime();
                $start = Carbon::now()->subDays($days)->toDateTime();

                return [$start, $end];
            }
        }

        // $request->date() yields a Carbon (a DateTime) or null, and both
        // fallbacks are DateTime, so these are always DateTime instances
        $start = $request->date('start') ?? Carbon::now()->subDays(30)->toDateTime();
        $end   = $request->date('end') ?? Carbon::now()->toDateTime();

        return [$start, $end];
    }
}
