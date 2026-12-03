<?php

require_once __DIR__ . '/CovVehiclePapersHarness.php';

use Fleetbase\FleetOps\Console\Commands\WatchVehiclePapers;
use Fleetbase\FleetOps\Notifications\VehiclePaperAlert;
use Fleetbase\FleetOps\Notifications\VehiclePapersSummary;
use Fleetbase\FleetOps\Support\VehiclePaperKinds;
use Fleetbase\Models\File;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covPapers_watch')) {
    /** @return array{0: int, 1: string} the exit code and what the command printed */
    function covPapers_watch(array $options = []): array
    {
        $command = new WatchVehiclePapers();
        $command->setLaravel(app());
        $output = new BufferedOutput();
        $input  = new ArrayInput($options, $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new Illuminate\Console\OutputStyle($input, $output));

        return [$command->handle(), $output->fetch()];
    }

    /** What was sent: [notification, who to, state or "summary"]. */
    function covPapers_sent(): array
    {
        return array_map(fn ($sent) => [
            class_basename($sent['notification']),
            $sent['notifiable']->uuid,
            $sent['notification'] instanceof VehiclePaperAlert ? $sent['notification']->state . ':' . $sent['notification']->paper['paper_id'] : 'summary',
        ], covDriverTime_Db::$notified);
    }

    function covPapers_told(string $uuid): ?array
    {
        return File::where('uuid', $uuid)->first()->meta['told'] ?? null;
    }

    /** Mail links are built by Utils::consoleUrl(), which asks the app its environment. */
    function covPapers_mail($notification)
    {
        $previous = Illuminate\Container\Container::getInstance();
        $app      = new class extends Illuminate\Container\Container {
            public function environment(...$environments)
            {
                return false;
            }
        };
        $app->instance('config', $previous->make('config'));
        Illuminate\Container\Container::setInstance($app);

        try {
            return $notification->toMail(null);
        } finally {
            Illuminate\Container\Container::setInstance($previous);
        }
    }

    function covPapers_watchWorld(array $notify = []): void
    {
        covPapers_fleetWorld();
        covPapers_gbKinds($notify);
        covDriverTime_Db::fakeNotifications();
        config(['fleetbase.console.host' => 'console.test', 'fleetbase.console.secure' => true]);
    }
}

test('each needed paper that ends soon or has ended is told once, to the owner and administrators, and remembered on the paper', function () {
    covPapers_watchWorld();
    covDriverTime_Db::insert('users', ['uuid' => 'ana', 'public_id' => 'user_ana', 'company_uuid' => 'company-1', 'name' => 'Ana Ruiz', 'email' => 'ana@example.com']);
    covDriverTime_Db::insert('company_users', ['uuid' => 'cu-ana', 'company_uuid' => 'company-1', 'user_uuid' => 'ana', 'status' => 'active']);
    covDriverTime_Db::insert('roles', ['id' => 'role-admin', 'name' => 'Administrator']);
    covDriverTime_Db::insert('model_has_roles', ['role_id' => 'role-admin', 'model_uuid' => 'cu-ana']);

    [$code, $printed] = covPapers_watch();
    $sent             = covPapers_sent();
    expect($code)->toBe(0)
        ->and($printed)->toContain('expired: MOT certificate for Truck 5 (file_mot-t5)')
        ->and($printed)->toContain('Told dispatch about 3 paper(s) and 0 summary(ies).')
        ->and(array_unique(array_column($sent, 2)))->toEqualCanonicalizing(['expiring:file_ins-old', 'expiring:file_mot-12', 'expired:file_mot-t5'])
        ->and(array_unique(array_column($sent, 1)))->toEqualCanonicalizing(['owner-1', 'ana'])
        ->and($sent)->toHaveCount(6)
        // An ended paper is not told it ends soon afterwards.
        ->and(covPapers_told('mot-t5'))->toBe(['expires_at' => '2026-11-28', 'expired' => '2026-12-02', 'expiring' => '2026-12-02'])
        ->and(covPapers_told('ins-old'))->toBe(['expires_at' => '2026-12-14', 'expiring' => '2026-12-02'])
        // The papers' own dates are left alone.
        ->and(File::where('uuid', 'mot-t5')->first()->updated_at->toDateString())->toBe('2026-01-02')
        // Papers filling no slot, and renewals that have not started, are not told.
        ->and(covPapers_told('mot-t5-older'))->toBeNull();

    // Told once: the next day nothing new.
    covDriverTime_Db::$notified = [];
    Carbon::setTestNow(Carbon::parse('2026-12-03 07:00:00'));
    expect(covPapers_watch()[1])->toContain('about 0 paper(s)')
        ->and(covDriverTime_Db::$notified)->toBe([]);

    // When the insurance ends it is told again, as ended; an end date corrected is told afresh.
    Carbon::setTestNow(Carbon::parse('2026-12-15 07:00:00'));
    covDriverTime_Db::$connection->table('files')->where('uuid', 'mot-t5')->update(['meta' => json_encode(['kind_id' => 'kind_mot', 'expires_at' => '2026-12-01', 'told' => covPapers_told('mot-t5')])]);
    covPapers_watch();
    expect(array_unique(array_column(covPapers_sent(), 2)))->toContain('expired:file_mot-t5')
        ->and(covPapers_told('mot-t5')['expires_at'])->toBe('2026-12-01');
});

test('a dry run says what would be told and tells nobody', function () {
    covPapers_watchWorld();

    [, $printed] = covPapers_watch(['--dry' => true]);
    expect($printed)->toContain('Would tell dispatch about 3 paper(s)')
        ->and(covDriverTime_Db::$notified)->toBe([])
        ->and(covPapers_told('mot-t5'))->toBeNull();

    Carbon::setTestNow(Carbon::parse('2026-11-30 07:00:00'));
    expect(covPapers_watch(['--dry' => true])[1])->toContain('summary: 1 ended, 7 missing, 2 ending')
        ->and(VehiclePaperKinds::stored('company-1'))->not->toHaveKey('summary_sent_on');
});

test('on Mondays the chosen people get a summary of the worst ten, once, by console only when email is off', function () {
    covPapers_watchWorld(['roles' => ['Fleet managers'], 'email' => false]);
    covDriverTime_Db::insert('users', ['uuid' => 'ben', 'public_id' => 'user_ben', 'company_uuid' => 'company-1', 'name' => 'Ben', 'email' => 'ben@example.com']);
    covDriverTime_Db::insert('company_users', ['uuid' => 'cu-ben', 'company_uuid' => 'company-1', 'user_uuid' => 'ben', 'status' => 'active']);
    covDriverTime_Db::insert('roles', ['id' => 'role-fm', 'name' => 'Fleet managers']);
    covDriverTime_Db::insert('model_has_roles', ['role_id' => 'role-fm', 'model_uuid' => 'cu-ben']);
    Carbon::setTestNow(Carbon::parse('2026-11-30 07:00:00'));

    [, $printed] = covPapers_watch();
    $summary     = collect(covDriverTime_Db::$notified)->first(fn ($sent) => $sent['notification'] instanceof VehiclePapersSummary);
    expect($printed)->toContain('and 1 summary(ies)')
        ->and(array_unique(array_column(covPapers_sent(), 1)))->toBe(['ben'])
        ->and($summary['notification']->counts)->toBe(['ended' => 1, 'missing' => 7, 'ending' => 2, 'attention' => 4, 'total_vehicles' => 6])
        ->and($summary['notification']->worst)->toHaveCount(10)
        ->and($summary['notification']->via(null))->toBe(['database'])
        ->and(VehiclePaperKinds::stored('company-1')['summary_sent_on'])->toBe('2026-11-30');

    // Once that Monday.
    covDriverTime_Db::$notified = [];
    expect(covPapers_watch()[1])->toContain('and 0 summary(ies)');
});

test('no summary when everything is in order, or when the summary is switched off', function () {
    covPapers_watchWorld(['weekly_summary' => false]);
    Carbon::setTestNow(Carbon::parse('2026-11-30 07:00:00'));
    expect(covPapers_watch()[1])->toContain('and 0 summary(ies)');

    covPapers_boot('2026-11-30 07:00:00');
    covPapers_gbKinds();
    covDriverTime_Db::fakeNotifications();
    covPapers_vehicle('car-1');
    covPapers_paper('ins', 'car-1', ['kind_id' => 'kind_ins', 'expires_at' => '2027-08-06']);
    covPapers_paper('mot', 'car-1', ['kind_id' => 'kind_mot', 'expires_at' => '2027-08-06']);
    covPapers_paper('v5c', 'car-1', ['kind_id' => 'kind_v5c']);
    expect(covPapers_watch()[1])->toContain('about 0 paper(s) and 0 summary(ies)')
        ->and(covDriverTime_Db::$notified)->toBe([]);
});

test('organisations that have not saved kinds, have switched telling off, have no kinds, or are gone are left alone', function () {
    covPapers_watchWorld();
    $only = function (array $value, string $company = 'company-1') {
        covDriverTime_Db::$connection->table('settings')->delete();
        covDriverTime_Db::insert('settings', ['key' => VehiclePaperKinds::SETTINGS_PREFIX . $company, 'value' => json_encode($value)]);
    };
    $kinds = VehiclePaperKinds::settings('company-1')['kinds'];

    foreach ([
        [['kinds' => $kinds, 'configured' => false], 'company-1'],
        [['kinds' => $kinds, 'configured' => true, 'notify' => ['enabled' => false]], 'company-1'],
        [['kinds' => [], 'configured' => true], 'company-1'],
        [['kinds' => $kinds, 'configured' => true], 'company-gone'],
    ] as [$value, $company]) {
        $only($value, $company);
        expect(covPapers_watch()[1])->toContain('about 0 paper(s)');
    }
    expect(covDriverTime_Db::$notified)->toBe([]);
});

test('a send that fails is reported and the paper still counts as told; one organisation failing does not stop the rest; nobody to tell sends nothing', function () {
    covPapers_watchWorld();
    covDriverTime_Db::fakeNotifications(new RuntimeException('mail is down'));

    expect(covPapers_watch()[1])->toContain('about 3 paper(s)')
        ->and(covDriverTime_Db::$reported[0]->getMessage())->toBe('mail is down')
        ->and(covPapers_told('mot-t5'))->not->toBeNull();

    // An organisation with no owner and no administrators: told, but there is nobody to send to.
    covDriverTime_Db::$reported = [];
    covDriverTime_Db::$connection->table('files')->update(['meta' => json_encode(['kind_id' => 'kind_mot', 'expires_at' => '2026-11-01'])]);
    covDriverTime_Db::$connection->table('companies')->update(['owner_uuid' => null]);
    expect(covPapers_watch()[1])->toContain('Told dispatch about')
        ->and(covDriverTime_Db::$reported)->toBe([]);

    // Something broken for one organisation is reported and the run carries on.
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('model_has_roles');
    [$code, $printed] = covPapers_watch();
    expect($code)->toBe(0)
        ->and($printed)->toContain('about 0 paper(s)')
        ->and(covDriverTime_Db::$reported)->toHaveCount(1);
});

test('what dispatch reads: the paper alert and the weekly summary, in the console and by email', function () {
    config(['fleetbase.console.host' => 'console.test', 'fleetbase.console.secure' => true]);
    $paper = ['kind_name' => 'Insurance certificate', 'vehicle' => 'Van 12', 'vehicle_id' => 'vehicle_12', 'plate_number' => 'WD68 KXR', 'paper_id' => 'file_ins', 'expires_at' => '2026-12-14', 'days_left' => 30];

    $ending = new VehiclePaperAlert('expiring', $paper);
    $mail   = covPapers_mail($ending);
    expect($ending->via(null))->toBe(['database', 'mail'])
        ->and($ending->title())->toBe('Ends soon: Insurance certificate for Van 12 WD68 KXR')
        ->and($ending->sentence())->toBe('Insurance certificate for Van 12 WD68 KXR ends in 30 days, on 14 Dec 2026.')
        ->and($mail->subject)->toBe('Ends soon: Insurance certificate for Van 12 WD68 KXR')
        ->and($mail->actionText)->toBe('Open Papers in Fleet-Ops')
        ->and($mail->actionUrl)->toContain('console.test')
        ->and($mail->actionUrl)->toContain('fleet-ops/maintenance/papers')
        ->and($ending->toArray(null))->toMatchArray(['event' => 'vehicle_paper.ending', 'state' => 'expiring', 'paper_id' => 'file_ins', 'vehicle_id' => 'vehicle_12'])
        ->and((new VehiclePaperAlert('expiring', array_merge($paper, ['days_left' => 1])))->sentence())->toContain('ends in 1 day, on')
        ->and((new VehiclePaperAlert('expiring', [], false))->via(null))->toBe(['database'])
        ->and((new VehiclePaperAlert('expiring', []))->sentence())->toBe('A paper for a vehicle ends in 0 days, on with no date.');

    $ended = new VehiclePaperAlert('expired', array_merge($paper, ['kind_name' => 'MOT certificate', 'vehicle' => 'Truck 5', 'plate_number' => 'PO67 WNE', 'expires_at' => '2026-11-28']));
    expect($ended->title())->toBe('Ended: MOT certificate for Truck 5 PO67 WNE')
        ->and($ended->sentence())->toBe('MOT certificate for Truck 5 PO67 WNE ended 28 Nov 2026. Renew it before the vehicle goes out.')
        ->and($ended->toArray(null)['event'])->toBe('vehicle_paper.ended');

    $worst = [
        ['status' => 'expired', 'kind_name' => 'MOT certificate', 'vehicle' => 'Truck 5', 'plate_number' => 'PO67 WNE', 'expires_at' => '2026-11-28'],
        ['status' => 'missing', 'kind_name' => 'Operator licence disc', 'vehicle' => 'Van 12', 'plate_number' => null, 'expires_at' => null],
        ['status' => 'expiring', 'kind_name' => 'Insurance certificate', 'vehicle' => 'Van 12', 'plate_number' => 'WD68 KXR', 'expires_at' => '2026-12-14'],
    ];
    $summary = new VehiclePapersSummary(['ended' => 2, 'missing' => 2, 'ending' => 4, 'attention' => 5, 'total_vehicles' => 48], $worst);
    $mail    = covPapers_mail($summary);
    expect($summary->via(null))->toBe(['database', 'mail'])
        ->and($summary->title())->toBe('Vehicle papers: 2 ended, 2 missing, 4 ending soon')
        ->and($summary->sentence())->toBe('5 of your 48 vehicles need a paper seen to.')
        ->and((new VehiclePapersSummary(['attention' => 1, 'total_vehicles' => 3]))->sentence())->toBe('1 of your 3 vehicles needs a paper seen to.')
        ->and((new VehiclePapersSummary())->title())->toBe('Vehicle papers: 0 ended, 0 missing, 0 ending soon')
        ->and($mail->subject)->toBe('Vehicle papers: 2 ended, 2 missing, 4 ending soon')
        ->and($mail->introLines)->toBe([
            '5 of your 48 vehicles need a paper seen to.',
            'Ended · MOT certificate · Truck 5 PO67 WNE · ended 28 Nov 2026',
            'Missing · Operator licence disc · Van 12 · none on file',
            'Ends soon · Insurance certificate · Van 12 WD68 KXR · ends 14 Dec 2026',
        ])
        ->and($summary->toArray(null))->toMatchArray(['event' => 'vehicle_paper.weekly_summary', 'counts' => $summary->counts, 'worst' => $worst]);
});
