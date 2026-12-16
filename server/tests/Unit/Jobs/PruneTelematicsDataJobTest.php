<?php

use Fleetbase\FleetOps\Console\Commands\PruneTelematicsData;
use Fleetbase\FleetOps\Jobs\PruneTelematicsDataJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The on-demand cleanup job is unique per company and runs the prune command
 * directly, without the console kernel's command registry.
 */
class FleetOpsPruneCommandRunRecorder extends PruneTelematicsData
{
    public array $runs   = [];
    public int $exitCode = 0;

    public function run(InputInterface $input, OutputInterface $output): int
    {
        // Record the options the command receives, not the input's printed form, which
        // differs between Symfony Console releases (`--no-lock=1` before 7.4.27, `--no-lock` after)
        $this->runs[] = array_filter([
            'no-lock'      => $input->hasParameterOption('--no-lock'),
            'max-batches'  => $input->getParameterOption('--max-batches', null),
            'company'      => $input->getParameterOption('--company', null),
            'orphans-only' => $input->hasParameterOption('--orphans-only'),
        ], fn ($value) => $value !== null && $value !== false);

        return $this->exitCode;
    }
}

test('prune job is unique per company and runs the command for that company without the process lock', function () {
    $recorder = new FleetOpsPruneCommandRunRecorder();
    app()->instance(PruneTelematicsData::class, $recorder);
    try {
        $job = new PruneTelematicsDataJob('company-1');
        expect($job)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeUnique::class)
            ->and($job->uniqueId())->toBe('company-1')
            ->and($job->uniqueFor)->toBe(900)
            ->and($job->tries)->toBe(1)
            ->and($job->timeout)->toBeLessThan(90)
            ->and($job->failOnTimeout)->toBeTrue()
            ->and($job->queue)->toBe(config('telematics.telemetry.ingestion_queue', 'default'))
            ->and($job->parameters())->toBe(['--no-lock' => true, '--max-batches' => 200, '--company' => 'company-1']);
        $job->handle();

        (new PruneTelematicsDataJob(null, 25))->handle();
        $orphans = new PruneTelematicsDataJob(null, 25, true);
        $orphans->handle();
        expect((new PruneTelematicsDataJob())->uniqueId())->toBe('all')
            ->and($orphans->uniqueId())->toBe('orphans')
            ->and($orphans->parameters())->toBe(['--no-lock' => true, '--max-batches' => 25, '--orphans-only' => true])
            ->and($recorder->runs)->toBe([
                ['no-lock' => true, 'max-batches' => 200, 'company' => 'company-1'],
                ['no-lock' => true, 'max-batches' => 25],
                ['no-lock' => true, 'max-batches' => 25, 'orphans-only' => true],
            ])
            ->and($recorder->getLaravel())->toBe(app());

        $recorder->exitCode = PruneTelematicsData::FAILURE;
        expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Telematics cleanup failed with exit code 1.');
    } finally {
        app()->forgetInstance(PruneTelematicsData::class);
    }
});
