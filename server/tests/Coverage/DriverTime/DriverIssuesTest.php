<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Listeners\NotifyDriverOfIssueComment;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel;
use Fleetbase\FleetOps\Notifications\IssueUpdated;
use Fleetbase\FleetOps\Observers\IssueObserver;
use Fleetbase\FleetOps\Support\DriverIssues;
use Fleetbase\Models\Comment;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_issuesWorld')) {
    function covDriverTime_issuesWorld(array $settings = []): Fleetbase\FleetOps\Models\Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        covDriverTime_Db::fakeNotifications();
        $driver = covDriverTime_Db::seedDriver(['vehicle_uuid' => 'vehicle-1']);
        covDriverTime_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Pat Dispatcher', 'company_uuid' => 'company-1']);
        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'name' => 'Van 7']);
        covDriverTime_Db::navigatorSettings('company-1', $settings);

        $issue = fn (string $uuid, array $row) => covDriverTime_Db::insert('issues', array_merge(['uuid' => $uuid, 'public_id' => 'issue_' . $uuid, 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'reported_by_uuid' => 'user-1', 'status' => 'pending', 'title' => 'Flat tyre'], $row));
        $issue('resolved', ['status' => 'resolved', 'issue_id' => 'ISS-1']);
        $issue('closed', ['status' => 'wont-fix']);
        $issue('open', ['status' => 'pending']);
        $issue('theirs', ['driver_uuid' => 'driver-2', 'reported_by_uuid' => 'user-dispatch']);
        $issue('filed', ['reported_by_uuid' => null]);

        return $driver;
    }

    function covDriverTime_issue(string $uuid): Issue
    {
        return Issue::withoutGlobalScopes()->where('uuid', $uuid)->first();
    }
}

test('the driver reads four words for the console\'s statuses, however they are written', function () {
    expect(DriverIssues::normalize(' In-Progress '))->toBe('in_progress')
        ->and(DriverIssues::normalize(null))->toBe('')
        ->and(DriverIssues::groupOf('wont-fix'))->toBe('closed')
        ->and(DriverIssues::groupOf('monitoring'))->toBe('resolved')
        ->and(DriverIssues::groupOf('awaiting parts'))->toBe('in_progress')
        ->and(DriverIssues::groupOf('our-own-status'))->toBe('open')
        ->and(DriverIssues::storedStatusesOf('closed'))->toBe(['closed', 'wont_fix', 'duplicate', 'canceled', 'cancelled', 'wont-fix'])
        ->and(DriverIssues::storedStatusesOf('resolved'))->toBe(['resolved', 'completed', 'monitoring'])
        ->and(DriverIssues::storedStatusesOf('in_progress'))->toContain('in-progress', 'awaiting-vendor')
        ->and(DriverIssues::storedStatusesOf('open'))->toBe([])
        ->and(DriverIssues::groupLabel('in_progress'))->toBe('In progress')
        ->and(DriverIssues::groupLabel('resolved'))->toBe('Resolved')
        ->and(DriverIssues::groupLabel('closed'))->toBe('Closed')
        ->and(DriverIssues::groupLabel('open'))->toBe('Open');
});

test('an issue is called by its title, else the start of its report, its category, or "Your issue"', function () {
    $issue = fn (array $attributes) => tap(new Issue(), fn ($model) => $model->setRawAttributes($attributes));

    expect(DriverIssues::heading($issue(['title' => 'Flat tyre'])))->toBe('Flat tyre')
        ->and(DriverIssues::heading($issue(['title' => 'Issue reported on 03 Jun 26, 10:00', 'report' => "<p>Brake light out</p>\nSince this morning"])))->toBe('Brake light out')
        ->and(DriverIssues::heading($issue(['title' => '', 'category' => 'vehicle_damage'])))->toBe('Vehicle Damage')
        ->and(DriverIssues::heading($issue([])))->toBe('Your issue');
});

test('from the app a driver may only close a resolved issue or reopen one, as the organization allows', function () {
    covDriverTime_issuesWorld();

    $resolved = covDriverTime_issue('resolved');
    expect(DriverIssues::refusalForDriverStatus($resolved, null, 'user-1'))->toBeNull()
        ->and(DriverIssues::refusalForDriverStatus($resolved, 'Resolved', 'user-1'))->toBeNull()
        ->and(DriverIssues::refusalForDriverStatus(covDriverTime_issue('theirs'), 'closed', 'user-1'))->toBe('Only the driver who reported this issue can change its status from the app.')
        ->and(DriverIssues::refusalForDriverStatus($resolved, 'closed', 'user-1'))->toBe('Dispatch closes resolved issues.')
        ->and(DriverIssues::refusalForDriverStatus($resolved, 're-opened', 'user-1'))->toBeNull()
        ->and(DriverIssues::refusalForDriverStatus(covDriverTime_issue('open'), 're_opened', 'user-1'))->toBe('Only a resolved or closed issue can be reopened.')
        ->and(DriverIssues::refusalForDriverStatus($resolved, 'in_progress', 'user-1'))->toBe('Dispatch sets this status. From the app an issue can only be closed or reopened.');

    covDriverTime_Db::navigatorSettings('company-1', ['allowDriverCloseIssues' => true, 'allowDriverReopenIssues' => false]);
    expect(DriverIssues::refusalForDriverStatus($resolved, 'closed', 'user-1'))->toBeNull()
        ->and(DriverIssues::refusalForDriverStatus(covDriverTime_issue('open'), 'closed', 'user-1'))->toBe('An issue can be closed from the app once it is resolved.')
        ->and(DriverIssues::refusalForDriverStatus(covDriverTime_issue('closed'), 're-opened', 'user-1'))->toBe('Dispatch reopens issues. Report it again instead.');
});

test('the driver\'s issue is the one they reported or one filed against them', function () {
    covDriverTime_issuesWorld();

    $noDriver = new Issue();
    $noDriver->setRawAttributes(['reported_by_uuid' => 'user-dispatch']);

    expect(DriverIssues::isTheDriversIssue(covDriverTime_issue('open'), null))->toBeFalse()
        ->and(DriverIssues::isTheDriversIssue(covDriverTime_issue('open'), 'user-1'))->toBeTrue()
        ->and(DriverIssues::isTheDriversIssue(covDriverTime_issue('filed'), 'user-1'))->toBeTrue()
        ->and(DriverIssues::isTheDriversIssue(covDriverTime_issue('filed'), 'user-dispatch'))->toBeFalse()
        ->and(DriverIssues::isTheDriversIssue($noDriver, 'user-1'))->toBeFalse();
});

test('a request is a driver\'s own when it is signed with a person\'s token', function () {
    $person = Request::create('/');
    $person->attributes->set('fleetops.person_token', true);
    $key = Request::create('/');
    $key->attributes->set('fleetops.person_token', false);
    $broken             = Request::create('/');
    $broken->attributes = new class extends Symfony\Component\HttpFoundation\ParameterBag {
        public function has(string $key): bool
        {
            throw new RuntimeException('no attributes here');
        }
    };

    expect(DriverIssues::isUserTokenRequest($person))->toBeTrue()
        ->and(DriverIssues::isUserTokenRequest($key))->toBeFalse()
        ->and(DriverIssues::isUserTokenRequest($broken))->toBeFalse();
});

test('each issue on the list carries its newest note or status change, with who and when', function () {
    covDriverTime_issuesWorld();
    $type = Issue::class;
    covDriverTime_Db::insert('comments', ['uuid' => 'c-1', 'subject_uuid' => 'open', 'subject_type' => $type, 'author_uuid' => 'user-dispatch', 'content' => '<b>Fitter</b> booked', 'created_at' => '2026-06-03 09:00:00']);
    covDriverTime_Db::insert('comments', ['uuid' => 'c-2', 'subject_uuid' => 'open', 'subject_type' => $type, 'author_uuid' => 'user-dispatch', 'content' => 'Internal only', 'meta' => json_encode(['visibility' => 'internal']), 'created_at' => '2026-06-03 09:30:00']);
    covDriverTime_Db::insert('comments', ['uuid' => 'c-3', 'subject_uuid' => 'resolved', 'subject_type' => $type, 'author_uuid' => 'user-1', 'content' => 'Thanks', 'created_at' => '2026-06-02 09:00:00']);
    covDriverTime_Db::insert('activity_log', ['subject_type' => $type, 'subject_id' => 'resolved', 'causer_type' => Fleetbase\Models\User::class, 'causer_id' => 'user-dispatch', 'event' => 'updated', 'properties' => json_encode(['old' => ['status' => 'pending'], 'attributes' => ['status' => 'resolved']]), 'created_at' => '2026-06-02 10:00:00']);
    covDriverTime_Db::insert('activity_log', ['subject_type' => $type, 'subject_id' => 'open', 'event' => 'updated', 'properties' => json_encode(['old' => ['status' => 'pending'], 'attributes' => ['status' => 'in-progress']]), 'created_at' => '2026-06-03 08:00:00']);
    covDriverTime_Db::insert('activity_log', ['subject_type' => $type, 'subject_id' => 'open', 'event' => 'updated', 'properties' => json_encode(['old' => ['title' => 'A'], 'attributes' => ['title' => 'B']]), 'created_at' => '2026-06-03 09:45:00']);
    covDriverTime_Db::insert('activity_log', ['subject_type' => $type, 'subject_id' => 'open', 'event' => 'updated', 'properties' => json_encode(['old' => ['status' => 'pending'], 'attributes' => ['status' => 'pending']]), 'created_at' => '2026-06-03 09:50:00']);

    $issues = Issue::withoutGlobalScopes()->whereIn('uuid', ['open', 'resolved', 'closed'])->get();
    $latest = DriverIssues::latestUpdates($issues, 'user-1');

    expect($latest['open'])->toBe(['type' => 'note', 'text' => 'Fitter booked', 'actor_name' => 'Pat Dispatcher', 'by_you' => false, 'created_at' => '2026-06-03 09:00:00'])
        ->and($latest['resolved'])->toBe(['type' => 'status', 'from' => 'pending', 'to' => 'resolved', 'actor_name' => 'Pat Dispatcher', 'by_you' => false, 'created_at' => '2026-06-02 10:00:00'])
        ->and($latest)->not->toHaveKey('closed')
        ->and(DriverIssues::latestUpdates(collect(), 'user-1'))->toBe([]);

    // Tables that cannot be read leave the list without its latest words.
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('comments');
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('activity_log');
    expect(DriverIssues::latestUpdates($issues, null))->toBe([]);
});

test('the reporting driver is told when dispatch moves the issue, never about their own change', function () {
    covDriverTime_issuesWorld();
    session(['user' => 'user-dispatch']);
    $open = covDriverTime_issue('open');

    DriverIssues::notifyStatusChanged($open, 'pending', 'Pending', 'user-dispatch');
    DriverIssues::notifyStatusChanged($open, 'pending', 'in-progress', 'user-1');
    DriverIssues::notifyStatusChanged(covDriverTime_issue('theirs'), 'pending', 'resolved', 'user-dispatch');
    expect(covDriverTime_Db::$notified)->toBe([]);

    $open->status = 'in-progress';
    DriverIssues::notifyStatusChanged($open, 'pending', 'in-progress', 'user-dispatch');

    $sent = covDriverTime_Db::$notified[0]['notification'];
    expect(covDriverTime_Db::$notified[0]['notifiable']->uuid)->toBe('driver-1')
        ->and($sent)->toBeInstanceOf(IssueUpdated::class)
        ->and($sent->title)->toBe('Issue update · In progress')
        ->and($sent->message)->toBe('Flat tyre: now in progress.')
        ->and($sent->data)->toBe(['id' => 'issue_open', 'type' => 'issue_updated', 'issue' => 'issue_open', 'change' => 'status', 'status' => 'in-progress', 'from' => 'pending', 'group' => 'in_progress', 'actor_name' => 'Pat Dispatcher']);

    // A push that cannot be sent never fails the change.
    covDriverTime_Db::fakeNotifications(new RuntimeException('push is down'));
    DriverIssues::notifyStatusChanged($open, 'in-progress', 'resolved', 'user-dispatch');
});

test('the reporting driver is told of a note written to them, not an internal one nor their own', function () {
    covDriverTime_issuesWorld();
    $comment = function (array $attributes) {
        $comment = new Comment();
        $comment->setRawAttributes(array_merge(['uuid' => 'c-' . uniqid(), 'subject_type' => Issue::class, 'subject_uuid' => 'open', 'author_uuid' => 'user-dispatch', 'content' => 'Fitter booked for 2pm'], $attributes));

        return $comment;
    };

    DriverIssues::notifyCommented($comment(['subject_type' => 'Fleetbase\FleetOps\Models\Order']));
    DriverIssues::notifyCommented($comment(['meta' => json_encode(['visibility' => 'internal'])]));
    DriverIssues::notifyCommented($comment(['subject_uuid' => 'gone']));
    DriverIssues::notifyCommented($comment(['subject_uuid' => 'theirs']));
    DriverIssues::notifyCommented($comment(['author_uuid' => 'user-1']));
    expect(covDriverTime_Db::$notified)->toBe([]);

    covDriverTime_Db::insert('comments', ['uuid' => 'c-real', 'public_id' => 'comment_real', 'subject_type' => Issue::class, 'subject_uuid' => 'open', 'author_uuid' => 'user-dispatch', 'content' => '<p>Fitter booked for 2pm</p>']);
    $real = Comment::where('uuid', 'c-real')->first();
    (new NotifyDriverOfIssueComment())->handle(new Fleetbase\Events\CommentCreated($real));

    $sent = covDriverTime_Db::$notified[0]['notification'];
    expect($sent->title)->toBe('Issue update · Open')
        ->and($sent->message)->toBe('Flat tyre: "Fitter booked for 2pm"')
        ->and($sent->data['change'])->toBe('note')
        ->and($sent->data['comment'])->toBe('comment_real')
        ->and($sent->data['actor_name'])->toBe('Pat Dispatcher');
});

test('the reporting driver is the one the issue is filed against, while their user reported it', function () {
    covDriverTime_issuesWorld();
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-nouser', 'public_id' => 'driver_nouser', 'company_uuid' => 'company-1']);

    $issue = fn (array $attributes) => tap(new Issue(), fn ($model) => $model->setRawAttributes($attributes));

    expect(DriverIssues::reportingDriver($issue([])))->toBeNull()
        ->and(DriverIssues::reportingDriver($issue(['driver_uuid' => 'driver-gone'])))->toBeNull()
        ->and(DriverIssues::reportingDriver($issue(['driver_uuid' => 'driver-nouser'])))->toBeNull()
        ->and(DriverIssues::reportingDriver($issue(['driver_uuid' => 'driver-1', 'reported_by_uuid' => 'user-dispatch'])))->toBeNull()
        ->and(DriverIssues::reportingDriver($issue(['driver_uuid' => 'driver-1']))->uuid)->toBe('driver-1');
});

test('the issue observer tells the driver only when the status moved', function () {
    covDriverTime_issuesWorld();
    session(['user' => 'user-dispatch']);

    $issue        = covDriverTime_issue('open');
    $issue->title = 'Flat front tyre';
    $issue->syncChanges();
    (new IssueObserver())->updated($issue);
    expect(covDriverTime_Db::$notified)->toBe([]);

    $issue->status = 'resolved';
    $issue->syncChanges();
    (new IssueObserver())->updated($issue);
    expect(covDriverTime_Db::$notified)->toHaveCount(1)
        ->and(covDriverTime_Db::$notified[0]['notification']->data['from'])->toBe('pending');
});

test('the issue update notification goes on the messages switch, to the driver\'s channels and their list', function () {
    $driver = covDriverTime_issuesWorld();
    session(['user' => null]);
    $issue = covDriverTime_issue('resolved');

    $note = new IssueUpdated($driver, $issue, IssueUpdated::CHANGE_NOTE, null, null);
    expect($note->message)->toBe('Flat tyre: now resolved.')
        ->and($note->data)->toBe(['id' => 'issue_resolved', 'type' => 'issue_updated', 'issue' => 'issue_resolved', 'issue_id' => 'ISS-1', 'change' => 'note', 'status' => 'resolved', 'group' => 'resolved'])
        ->and($note->via($driver))->toBe(['broadcast', NotificationChannels\Fcm\FcmChannel::class, NotificationChannels\Apn\ApnChannel::class, Fleetbase\Push\PushAppChannel::class, DriverInboxChannel::class])
        ->and($note->broadcastType())->toBe('issue.updated')
        ->and(array_map(fn ($channel) => $channel->name, $note->broadcastOn()))->toBe(['driver.driver-1', 'driver.driver_one'])
        ->and($note->toArray())->toBe(['event' => 'issue.updated', 'title' => 'Issue update · Resolved', 'body' => 'Flat tyre: now resolved.', 'data' => $note->data])
        ->and($note->toBroadcast($driver)->data['data'])->toBe($note->data)
        ->and(covDriverTime_Db::attempt(fn () => $note->toFcm($driver)))->toBeObject()
        ->and(covDriverTime_Db::attempt(fn () => $note->toApn($driver)))->toBeObject();

    // Switched off "messages": only the live channels and the list.
    covDriverTime_Db::$connection->table('users')->where('uuid', 'user-1')->update(['meta' => json_encode(['notification_preferences' => ['messages' => false]])]);
    $quiet = (new IssueUpdated(covDriverTime_Db::driver('driver-1'), $issue, IssueUpdated::CHANGE_STATUS))->via(covDriverTime_Db::driver('driver-1'));
    expect($quiet)->toContain('broadcast', DriverInboxChannel::class);

    // A status with nothing set reads as pending.
    $blank = new Issue();
    $blank->setRawAttributes(['public_id' => 'issue_blank', 'title' => 'Mirror']);
    expect((new IssueUpdated($driver, $blank, IssueUpdated::CHANGE_STATUS))->message)->toBe('Mirror: now pending.');
});
