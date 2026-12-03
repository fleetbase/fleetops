<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\IssueController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\IssueController as InternalIssueController;
use Fleetbase\FleetOps\Http\Requests\CreateIssueRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateIssueRequest;
use Fleetbase\FleetOps\Http\Resources\v1\Issue as IssueResource;
use Fleetbase\FleetOps\Models\Issue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    app()->forgetInstance(InternalIssueController::class);
    app()->forgetInstance(Spatie\Activitylog\CauserResolver::class);
    Spatie\Activitylog\Facades\CauserResolver::clearResolvedInstances();
    covDriverTime_Db::reset();
});

if (!class_exists('covDriverTime_IssueControllerProbe')) {
    /** The public issue endpoints, answering with the issue itself rather than its resource. */
    class covDriverTime_IssueControllerProbe extends IssueController
    {
        protected function issueResource(Issue $issue)
        {
            return $issue;
        }

        protected function issueResourceCollection($results)
        {
            return $results;
        }

        protected function deletedIssueResource(Issue $issue)
        {
            return ['deleted' => $issue->uuid];
        }
    }

    /** Remembers who the activity log was told made a change. */
    class covDriverTime_CauserResolver
    {
        public array $causers = [];

        public function setCauser($causer)
        {
            $this->causers[] = $causer?->uuid;

            return $this;
        }

        public function resolve($subject = null)
        {
            return null;
        }
    }
}

if (!Request::hasMacro('getController')) {
    // Resolve the controller named by the current route action, as core's request does.
    Request::macro('getController', function () {
        $action = $this->route()?->getAction('controller');

        return $action ? app(explode('@', $action)[0]) : null;
    });
}

if (!Request::hasMacro('or')) {
    Request::macro('or', function (array $params = [], $default = null) {
        foreach ($params as $param) {
            if ($this->has($param)) {
                return $this->input($param);
            }
        }

        return $default;
    });
}

if (!function_exists('covDriverTime_queryRequest')) {
    /** A list request routed to the public issue query, as the router hands it over. */
    function covDriverTime_queryRequest(array $input): Request
    {
        $request = Request::create('/v1/issues', 'GET', $input);
        $store   = app('session.store');
        $store->put('company', 'company-1');
        $request->setLaravelSession($store);
        $request->setRouteResolver(fn () => new class {
            public function getAction($key = null)
            {
                $action = IssueController::class . '@query';

                return $key === null ? ['controller' => $action] : $action;
            }

            public function getActionMethod()
            {
                return 'query';
            }

            public function getName()
            {
                return 'api.v1.issues.query';
            }

            public function uri()
            {
                return 'v1/issues';
            }

            public function parameters()
            {
                return [];
            }

            public function parameter($name = null, $default = null)
            {
                return $default;
            }
        });
        app()->instance('request', $request);

        return $request;
    }
}

if (!function_exists('covDriverTime_personRequest')) {
    /** A request signed with the driver's own token, as the Navigator app sends it. */
    function covDriverTime_personRequest(string $class, string $method, array $input)
    {
        $request = $class::create('/v1/issues', $method, $input);
        $request->attributes->set('fleetops.person_token', true);

        return $request;
    }
}

if (!function_exists('covDriverTime_issueControllerWorld')) {
    function covDriverTime_issueControllerWorld(): covDriverTime_CauserResolver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        covDriverTime_Db::fakeNotifications();
        config(['filesystems.default' => 'public', 'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir() . '/cov-driver-time-issues', 'url' => 'https://files.test/storage']]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        $causer = new covDriverTime_CauserResolver();
        app()->instance(Spatie\Activitylog\CauserResolver::class, $causer);
        Spatie\Activitylog\Facades\CauserResolver::clearResolvedInstances();

        covDriverTime_Db::seedDriver(['vehicle_uuid' => 'vehicle-1']);
        covDriverTime_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Pat Dispatcher', 'company_uuid' => 'company-1']);
        covDriverTime_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'tracking_number' => 'TRK-001']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-1']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-x', 'public_id' => 'order_elsewhere', 'company_uuid' => 'company-2']);
        $issue = fn (string $uuid, ?string $status, array $row = []) => covDriverTime_Db::insert('issues', array_merge(['uuid' => $uuid, 'public_id' => 'issue_' . $uuid, 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'reported_by_uuid' => 'user-1', 'title' => 'Issue ' . $uuid, 'status' => $status, 'created_at' => '2026-06-01 00:00:00'], $row));
        $issue('pending', 'pending');
        $issue('working', 'in-progress');
        $issue('fixed', 'resolved', ['order_uuid' => 'order-1']);
        $issue('gone', 'wont-fix');
        $issue('blank', null);

        return $causer;
    }
}

test('a driver\'s report from the app starts as every report does, about an order of their own organization, with its photos', function () {
    covDriverTime_issueControllerWorld();
    $controller = new covDriverTime_IssueControllerProbe();
    $png        = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';
    $jpeg       = base64_encode("\xFF\xD8\xFF\xE0" . str_repeat('j', 40));

    $elsewhere = covDriverTime_Db::asPerson(fn () => $controller->create(covDriverTime_personRequest(CreateIssueRequest::class, 'POST', ['driver' => 'driver_one', 'report' => 'Late', 'order' => 'order_elsewhere'])));
    expect($elsewhere->getStatusCode())->toBe(404)
        ->and($elsewhere->getData(true))->toBe(['error' => 'Order the issue is about not found.']);

    $issue = covDriverTime_Db::asPerson(fn () => $controller->create(covDriverTime_personRequest(CreateIssueRequest::class, 'POST', [
        'driver'   => 'driver_one',
        'category' => 'vehicle',
        'report'   => 'Wing mirror cracked',
        'status'   => 'resolved',
        'order'    => 'order_one',
        'photos'   => [
            'data:image/png;base64,' . $png,
            "  {$jpeg}\n",
            base64_encode('%PDF-1.4 not a picture'),
            ['not a string'],
        ],
    ])));

    expect($issue)->toBeInstanceOf(Issue::class)
        // The app does not set its own status: the one it sent is dropped.
        ->and($issue->status)->toBeNull()
        ->and($issue->order_uuid)->toBe('order-1')
        ->and($issue->driver_uuid)->toBe('driver-1')
        ->and($issue->reported_by_uuid)->toBe('user-1')
        ->and($issue->vehicle_uuid)->toBe('vehicle-1')
        ->and($issue->relationLoaded('files'))->toBeTrue()
        ->and($issue->order->trackingNumber->tracking_number)->toBe('TRK-001');

    $photos = covDriverTime_Db::$connection->table('files')->where('subject_uuid', $issue->uuid)->orderBy('id')->get();
    expect($photos)->toHaveCount(2)
        ->and($photos->pluck('type')->all())->toBe(['issue_photo', 'issue_photo'])
        ->and($photos->pluck('content_type')->all())->toBe(['image/png', 'image/jpeg'])
        ->and($photos->pluck('uploader_uuid')->unique()->all())->toBe(['user-1'])
        ->and($photos->pluck('company_uuid')->unique()->all())->toBe(['company-1']);
});

test('a photo the disk will not take, or that fails, is skipped and the report still files', function () {
    covDriverTime_issueControllerWorld();
    $storePhotos = new ReflectionMethod(IssueController::class, 'storePhotos');
    $issue       = Issue::where('uuid', 'pending')->first();
    $png         = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';

    $disk = new class {
        public bool $fail = false;

        public function put(...$arguments)
        {
            if ($this->fail) {
                throw new RuntimeException('disk is full');
            }

            return false;
        }
    };
    app()->instance('filesystem', new class($disk) {
        public function __construct(public $disk)
        {
        }

        public function disk($name = null)
        {
            return $this->disk;
        }
    });
    Illuminate\Support\Facades\Storage::clearResolvedInstances();
    Illuminate\Support\Facades\Storage::swap(app('filesystem'));

    expect($storePhotos->invoke(new IssueController(), $issue, [$png], 'user-1'))->toBe(0);
    $disk->fail = true;
    expect($storePhotos->invoke(new IssueController(), $issue, [$png], null))->toBe(0);
});

test('a driver may only close or reopen their own issue; dispatch moves it, relinks or unlinks its order, and is named as the causer', function () {
    $causer = covDriverTime_issueControllerWorld();
    covDriverTime_Db::navigatorSettings('company-1', ['allowDriverCloseIssues' => false]);
    $controller = new covDriverTime_IssueControllerProbe();

    $refused = covDriverTime_Db::asPerson(fn () => $controller->update('issue_fixed', covDriverTime_personRequest(UpdateIssueRequest::class, 'PUT', ['status' => 'closed'])));
    expect($refused->getStatusCode())->toBe(403)
        ->and($refused->getData(true))->toBe(['error' => 'Dispatch closes resolved issues.']);

    $reopened = covDriverTime_Db::asPerson(fn () => $controller->update('issue_fixed', covDriverTime_personRequest(UpdateIssueRequest::class, 'PUT', ['status' => 're-opened'])));
    expect($reopened->status)->toBe('re-opened')
        ->and($causer->causers)->toBe(['user-1', null]);

    // Dispatch, with an API key.
    session(['user' => 'user-dispatch']);
    $missing = $controller->update('issue_pending', UpdateIssueRequest::create('/v1/issues/issue_pending', 'PUT', ['order' => 'order_elsewhere']));
    expect($missing->getStatusCode())->toBe(404);

    $linked = $controller->update('issue_pending', UpdateIssueRequest::create('/v1/issues/issue_pending', 'PUT', ['order' => 'order_one', 'status' => 'in_progress']));
    expect($linked->order_uuid)->toBe('order-1')
        ->and($linked->status)->toBe('in-progress');

    $unlinked = $controller->update('issue_pending', UpdateIssueRequest::create('/v1/issues/issue_pending', 'PUT', ['order' => '']));
    expect($unlinked->order_uuid)->toBeNull()
        ->and(covDriverTime_Db::$connection->table('issues')->where('uuid', 'pending')->value('order_uuid'))->toBeNull();

    // Without anyone signed in there is no causer to name.
    session(['user' => null]);
    $causer->causers = [];
    $controller->update('issue_pending', UpdateIssueRequest::create('/v1/issues/issue_pending', 'PUT', ['priority' => 'high']));
    expect($causer->causers)->toBe([]);
});

test('the list filters by the driver\'s word, loads each issue\'s order and its latest update', function () {
    covDriverTime_issueControllerWorld();
    $controller = new covDriverTime_IssueControllerProbe();
    covDriverTime_Db::insert('comments', ['uuid' => 'c-1', 'subject_type' => Issue::class, 'subject_uuid' => 'fixed', 'author_uuid' => 'user-1', 'content' => 'All good now', 'created_at' => '2026-06-02 00:00:00']);
    session(['user' => 'user-1']);

    $uuids = fn ($results) => collect($results instanceof Illuminate\Pagination\AbstractPaginator ? $results->items() : $results)->pluck('uuid')->sort()->values()->all();

    $open = $controller->query(covDriverTime_queryRequest(['group' => 'open', 'limit' => 50]));
    expect($uuids($open))->toBe(['blank', 'pending']);

    $resolved = $controller->query(covDriverTime_queryRequest(['group' => 'resolved', 'limit' => 50]));
    $first    = collect($resolved instanceof Illuminate\Pagination\AbstractPaginator ? $resolved->items() : $resolved)->first();
    expect($uuids($resolved))->toBe(['fixed'])
        ->and($first->getRelation('latestUpdate'))->toMatchArray(['type' => 'note', 'text' => 'All good now', 'by_you' => true]);

    expect($uuids($controller->query(covDriverTime_queryRequest(['group' => 'closed', 'limit' => 50]))))->toBe(['gone'])
        ->and($uuids($controller->query(covDriverTime_queryRequest(['limit' => 50]))))->toBe(['blank', 'fixed', 'gone', 'pending', 'working']);

    $found = $controller->find('issue_fixed');
    expect($found->getRelation('latestUpdate')['text'])->toBe('All good now')
        ->and($found->relationLoaded('files'))->toBeTrue();

    // A page of models (the console's paginated read) has each issue's order loaded in one go.
    $paged = new class extends covDriverTime_IssueControllerProbe {
        protected function queryIssues(Request $request)
        {
            return Issue::whereIn('uuid', ['fixed', 'pending'])->get();
        }
    };
    $models = $paged->query(new Request());
    expect($models->every(fn ($issue) => $issue->relationLoaded('order')))->toBeTrue()
        ->and($models->firstWhere('uuid', 'fixed')->order->trackingNumber->tracking_number)->toBe('TRK-001');

    // A plain array of rows is handed on untouched.
    $rows = new class extends covDriverTime_IssueControllerProbe {
        protected function queryIssues(Request $request)
        {
            return [['uuid' => 'fixed']];
        }
    };
    expect($rows->query(new Request()))->toBe([['uuid' => 'fixed']]);
});

test('the public resources wrap the issue as the API returns it', function () {
    covDriverTime_issueControllerWorld();
    $controller = new IssueController();
    $issue      = Issue::where('uuid', 'fixed')->first();
    $call       = fn (string $method, ...$arguments) => (new ReflectionMethod(IssueController::class, $method))->invoke($controller, ...$arguments);

    expect($call('issueResource', $issue))->toBeInstanceOf(IssueResource::class)
        ->and($call('deletedIssueResource', $issue)->resource->uuid)->toBe('fixed')
        ->and($call('issueResourceCollection', collect([$issue]))->collection->first()->resource->uuid)->toBe('fixed');
});

test('the timeline is the console\'s, without internal notes or anything that names a record by uuid', function () {
    covDriverTime_issueControllerWorld();
    $controller = new covDriverTime_IssueControllerProbe();
    session(['user' => 'user-1']);

    $console = new class {
        public int $status = 200;

        public function timeline($uuid)
        {
            return new JsonResponse(['events' => [
                ['id' => 'reported', 'type' => 'reported', 'label' => 'Reported', 'description' => 'Reported by Dana', 'actor_name' => 'Dana Driver', 'created_at' => '2026-06-01 00:00:00', 'meta' => ['actor_uuid' => 'user-1']],
                ['id' => 'status-1', 'type' => 'field_changed', 'label' => 'Status', 'description' => 'Status went from pending to resolved', 'meta' => ['field' => 'status', 'from' => 'pending', 'to' => 'resolved', 'actor_uuid' => 'user-dispatch']],
                ['id' => 'assignee-1', 'type' => 'field_changed', 'label' => 'Assignee', 'description' => 'Assigned to 0a1b-uuid', 'meta' => ['field' => 'assigned_to_uuid', 'from' => 'x-uuid', 'to' => 'y-uuid']],
                ['id' => 'note-1', 'type' => 'correspondence_added', 'label' => 'Note', 'description' => 'Fitter boo…', 'meta' => ['content' => 'Fitter booked for 2pm', 'comment_public_id' => 'comment_one']],
                ['id' => 'note-2', 'type' => 'correspondence_added', 'label' => 'Note', 'description' => 'Short', 'meta' => ['comment_public_id' => 7]],
                ['id' => 'photo-1', 'type' => 'file_added', 'label' => 'Photo', 'description' => 'Photo added', 'meta' => ['file_name' => 'mirror.jpg', 'file_url' => 'https://files.test/mirror.jpg', 'file_content_type' => 'image/jpeg']],
                ['id' => 'internal-1', 'type' => 'correspondence_added', 'label' => 'Note', 'description' => 'Internal', 'meta' => ['visibility' => 'internal']],
            ]], $this->status);
        }
    };
    app()->instance(InternalIssueController::class, $console);

    $events = $controller->timeline('issue_fixed')->getData(true)['events'];

    expect(array_column($events, 'type'))->toBe(['reported', 'field_changed', 'field_changed', 'correspondence_added', 'correspondence_added', 'file_added'])
        ->and($events[0])->toMatchArray(['id' => 'event_' . substr(sha1('reported'), 0, 16), 'description' => 'Reported by Dana', 'actor_name' => 'Dana Driver', 'meta' => ['by_you' => true]])
        ->and($events[1]['meta'])->toBe(['field' => 'status', 'from' => 'pending', 'to' => 'resolved', 'by_you' => false])
        ->and($events[2]['description'])->toBe('Assigned To changed.')
        ->and($events[2]['meta'])->toBe(['field' => 'assigned_to', 'by_you' => false])
        ->and($events[3]['description'])->toBe('Fitter booked for 2pm')
        ->and($events[3]['meta'])->toBe(['comment_id' => 'comment_one', 'by_you' => false])
        ->and($events[4]['description'])->toBe('Short')
        ->and($events[5]['meta'])->toBe(['file_name' => 'mirror.jpg', 'file_url' => 'https://files.test/mirror.jpg', 'file_content_type' => 'image/jpeg', 'by_you' => false]);

    // The console could not build it: nothing to show.
    $console->status = 403;
    expect($controller->timeline('issue_fixed')->getData(true))->toBe(['events' => []]);

    // An event with nothing in it still reads.
    $publicEvent = new ReflectionMethod(IssueController::class, 'publicTimelineEvent');
    expect($publicEvent->invoke($controller, [], null)['meta'])->toEqual(['by_you' => false]);
});

test('issues not found answer 404 for each action, and one found is deleted', function () {
    covDriverTime_issueControllerWorld();
    $controller = new covDriverTime_IssueControllerProbe();

    expect($controller->timeline('issue_none')->getStatusCode())->toBe(404)
        ->and($controller->find('issue_none')->getStatusCode())->toBe(404)
        ->and($controller->delete('issue_none')->getStatusCode())->toBe(404)
        ->and($controller->update('issue_none', UpdateIssueRequest::create('/v1/issues/issue_none', 'PUT', []))->getStatusCode())->toBe(404)
        ->and($controller->create(CreateIssueRequest::create('/v1/issues', 'POST', ['driver' => 'driver_none']))->getStatusCode())->toBe(404)
        ->and($controller->delete('issue_gone'))->toBe(['deleted' => 'gone'])
        ->and(covDriverTime_Db::$connection->table('issues')->where('uuid', 'gone')->value('deleted_at'))->not->toBeNull();

    $findOrderUuid = new ReflectionMethod(IssueController::class, 'findOrderUuid');
    expect($findOrderUuid->invoke($controller, null, 'company-1'))->toBeNull()
        ->and($findOrderUuid->invoke($controller, 'order_one', 'company-1'))->toBe('order-1');
});

test('the issue resource finds the order it is about in the issue\'s own organization, from the column or the meta of older issues', function () {
    covDriverTime_issueControllerWorld();
    $linkedOrder = new ReflectionMethod(IssueResource::class, 'linkedOrder');

    $loaded = Issue::with('order')->where('uuid', 'fixed')->first();
    expect($linkedOrder->invoke(new IssueResource($loaded))->uuid)->toBe('order-1');

    $none = Issue::where('uuid', 'pending')->first();
    expect($linkedOrder->invoke(new IssueResource($none)))->toBeNull();

    // An older issue keeps its order in meta; the loaded relation came back empty.
    $older       = Issue::with('order')->where('uuid', 'working')->first();
    $older->meta = ['order_uuid' => 'order-1'];
    $order       = $linkedOrder->invoke(new IssueResource($older));
    expect($order->uuid)->toBe('order-1')
        ->and($order->relationLoaded('trackingNumber'))->toBeTrue()
        ->and($older->getRelation('order')->uuid)->toBe('order-1');

    // Another organization's order is not linked.
    $foreign       = Issue::where('uuid', 'blank')->first();
    $foreign->meta = ['order_uuid' => 'order-x'];
    expect($linkedOrder->invoke(new IssueResource($foreign)))->toBeNull();
});
