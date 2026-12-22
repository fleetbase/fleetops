<?php

/*
 * fleetops:move-sample-fleet: a step every ten seconds for a minute, one step with
 * --once, and nothing more once no sample moves.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Console\Commands\MoveSampleFleet;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\SampleFleetMovement;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

if (!class_exists('covSampleData_Sleep')) {
    /** The command's pauses, kept instead of slept while a test asks for it. */
    class covSampleData_Sleep
    {
        public static bool $fake = false;

        public static array $slept = [];
    }
}

if (!function_exists('Fleetbase\FleetOps\Console\Commands\sleep')) {
    eval('namespace Fleetbase\FleetOps\Console\Commands; function sleep($seconds) { if (\covSampleData_Sleep::$fake) { \covSampleData_Sleep::$slept[] = $seconds; return 0; } return \sleep($seconds); }');
}

beforeEach(function () {
    covSampleData_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00'));
    covSampleData_Sleep::$fake  = true;
    covSampleData_Sleep::$slept = [];
});

afterEach(function () {
    covSampleData_Sleep::$fake = false;
    covManifests_Db::reset();
});

if (!function_exists('covSampleData_moveFleet')) {
    /** company-1's sample driver on a loop of ten points, with someone at the console. */
    function covSampleData_activeSample(): void
    {
        covSampleData_Db::company();
        $console = covSampleData_Db::user('console');
        covManifests_Db::insert('personal_access_tokens', ['tokenable_type' => 'Fleetbase\\Models\\User', 'tokenable_id' => $console, 'last_used_at' => '2026-12-22 08:58:00']);
        covSampleData_Db::user('user-d1', ['type' => 'driver']);
        $route = array_map(fn ($i) => [1.0 + $i / 1000, 103.0], range(0, 9));
        covManifests_Db::insert('drivers', ['uuid' => 'd1', 'public_id' => 'driver_d1', 'company_uuid' => 'company-1', 'user_uuid' => 'user-d1', 'meta' => json_encode(['sample' => true, 'sample_route' => $route, 'sample_step' => 0])]);
    }

    function covSampleData_moveFleet(array $input = []): int
    {
        $command = new MoveSampleFleet();
        $command->setInput(new ArrayInput($input, $command->getDefinition()));
        $command->setOutput(new Illuminate\Console\OutputStyle(new ArrayInput([]), new BufferedOutput()));

        return $command->handle();
    }

    function covSampleData_step(): int
    {
        return Driver::where('uuid', 'd1')->first()->meta['sample_step'];
    }
}

test('a run moves the sample a step every ten seconds, six times', function () {
    covSampleData_activeSample();

    expect(covSampleData_moveFleet())->toBe(0)
        ->and(covSampleData_step())->toBe(SampleFleetMovement::TICKS)
        ->and(covSampleData_Sleep::$slept)->toBe(array_fill(0, SampleFleetMovement::TICKS - 1, SampleFleetMovement::TICK_SECONDS));
});

test('--once moves the sample one step and stops', function () {
    covSampleData_activeSample();

    expect(covSampleData_moveFleet(['--once' => true]))->toBe(0)
        ->and(covSampleData_step())->toBe(1)
        ->and(covSampleData_Sleep::$slept)->toBe([]);
});

test('a run stops at once when no sample moves', function () {
    covSampleData_Db::company();

    expect(covSampleData_moveFleet())->toBe(0)
        ->and(covSampleData_Sleep::$slept)->toBe([]);
});
