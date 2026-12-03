<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Notifications\VehiclePaperAlert;
use Fleetbase\FleetOps\Notifications\VehiclePapersSummary;
use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\FleetOps\Support\VehiclePaperKinds;
use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Tells dispatch about vehicle papers, daily.
 *
 * For each organisation that has saved its kinds of paper and has telling
 * switched on (Settings › Vehicle papers):
 *
 *   - each paper filling a vehicle's slot that has turned amber (it is within
 *     its kind's warning days) or has ended is told once per state, as a
 *     console notification and, when chosen, an email (VehiclePaperAlert). What
 *     was told is kept on the paper (`meta.told`), for its end date: a paper
 *     whose end date changes is told again.
 *   - on Mondays, a summary of what has ended, is missing or ends soon
 *     (VehiclePapersSummary), once that day; none when everything is in order.
 *
 * Organisations that have not saved their kinds yet are left alone: on upgrade
 * nothing is needed, and nobody is told about old papers.
 */
class WatchVehiclePapers extends Command
{
    protected $signature = 'fleetops:watch-vehicle-papers {--dry : Say what would be told without telling anyone}';

    protected $description = 'Tell dispatch once when a vehicle paper ends soon or has ended, and send the Monday summary.';

    public function handle(): int
    {
        $dry       = (bool) $this->option('dry');
        $told      = 0;
        $summaries = 0;

        $keys = Setting::where('key', 'like', VehiclePaperKinds::SETTINGS_PREFIX . '%')->pluck('key');
        foreach ($keys as $key) {
            try {
                [$papers, $summary] = $this->watch(substr($key, strlen(VehiclePaperKinds::SETTINGS_PREFIX)), $dry);
                $told += $papers;
                $summaries += $summary;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->info(($dry ? 'Would tell' : 'Told') . " dispatch about {$told} paper(s) and {$summaries} summary(ies).");

        return self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: int} papers told, summaries sent
     */
    protected function watch(string $companyUuid, bool $dry): array
    {
        $settings = VehiclePaperKinds::settings($companyUuid);
        $notify   = $settings['notify'];
        $company  = Company::where('uuid', $companyUuid)->first();
        if (!$company || !$settings['configured'] || !$notify['enabled'] || !$settings['kinds']) {
            return [0, 0];
        }

        $recipients = VehiclePaperKinds::recipients($company, $notify);
        $fleet      = VehicleDocuments::fleet($companyUuid, $settings);
        $today      = Carbon::today()->toDateString();
        $told       = 0;

        foreach ($fleet as $entry) {
            foreach ($entry['sheet']['slots'] as $slot) {
                $paper = $slot['paper'];
                $state = $slot['status'];
                if (!in_array($state, ['expiring', 'expired'], true)) {
                    continue;
                }
                $file = $entry['files']->get($paper['id']);
                $meta = (array) $file->meta;
                $was  = (array) ($meta['told'] ?? []);
                if (($was['expires_at'] ?? null) !== $paper['expires_at']) {
                    $was = ['expires_at' => $paper['expires_at']];
                }
                if (!empty($was[$state])) {
                    continue;
                }
                $told++;
                $this->line("{$state}: {$slot['kind']['name']} for {$entry['vehicle']->display_name} ({$paper['id']})");
                if ($dry) {
                    continue;
                }

                $this->send($recipients, new VehiclePaperAlert($state, [
                    'kind_name'    => $slot['kind']['name'],
                    'vehicle'      => $entry['vehicle']->display_name,
                    'vehicle_id'   => $entry['vehicle']->public_id,
                    'plate_number' => $entry['vehicle']->plate_number,
                    'paper_id'     => $paper['id'],
                    'expires_at'   => $paper['expires_at'],
                    'days_left'    => $paper['days_left'],
                ], $notify['email']));

                // An ended paper is not told it ends soon afterwards.
                $was[$state] = $today;
                $was['expiring'] ??= $today;
                $meta['told']     = $was;
                $file->meta       = $meta;
                $file->timestamps = false;
                $file->saveQuietly();
            }
        }

        return [$told, $this->summarise($companyUuid, $fleet, $recipients, $notify, $dry)];
    }

    protected function summarise(string $companyUuid, array $fleet, Collection $recipients, array $notify, bool $dry): int
    {
        $today    = Carbon::today()->toDateString();
        $problems = VehicleDocuments::problems($fleet);
        $stored   = VehiclePaperKinds::stored($companyUuid);
        if (!Carbon::today()->isMonday() || !$notify['weekly_summary'] || !$problems || ($stored['summary_sent_on'] ?? null) === $today) {
            return 0;
        }

        $vehicles = array_unique(array_column($problems, 'vehicle_id'));
        $counts   = [
            'ended'          => count(array_filter($problems, fn ($p) => $p['status'] === 'expired')),
            'missing'        => count(array_filter($problems, fn ($p) => $p['status'] === 'missing')),
            'ending'         => count(array_filter($problems, fn ($p) => $p['status'] === 'expiring')),
            'attention'      => count($vehicles),
            'total_vehicles' => count($fleet),
        ];
        $this->line("summary: {$counts['ended']} ended, {$counts['missing']} missing, {$counts['ending']} ending");
        if ($dry) {
            return 1;
        }

        $this->send($recipients, new VehiclePapersSummary($counts, array_slice($problems, 0, 10), $notify['email']));
        VehiclePaperKinds::remember($companyUuid, 'summary_sent_on', $today);

        return 1;
    }

    /** A failed send is reported and the paper still counts as told, so a broken mailer does not resend it every day. */
    protected function send(Collection $recipients, $notification): void
    {
        if ($recipients->isEmpty()) {
            return;
        }
        try {
            app(Dispatcher::class)->send($recipients, $notification);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
