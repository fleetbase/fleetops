<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverDocumentController;
use Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel;
use Fleetbase\FleetOps\Notifications\DriverDocumentReviewed;
use Fleetbase\FleetOps\Support\DriverDocuments;
use Fleetbase\FleetOps\Support\DriverOnboarding;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_documentsWorld')) {
    /** A driver held at pending by an organization that asks for a licence and insurance. */
    function covDriverTime_documentsWorld(string $status = 'pending'): Fleetbase\FleetOps\Models\Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        covDriverTime_Db::fakeNotifications();

        $root = sys_get_temp_dir() . '/cov-driver-time-docs-' . bin2hex(random_bytes(4));
        config([
            'filesystems.default'      => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => $root, 'url' => 'https://files.test/storage', 'visibility' => 'public'],
        ]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        app()->instance(Illuminate\Contracts\Filesystem\Factory::class, $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        $driver = covDriverTime_Db::seedDriver(['status' => $status]);
        covDriverTime_Db::insert('settings', ['key' => DriverOnboarding::SETTINGS_PREFIX . 'company-1', 'value' => json_encode([
            'enableDriverOnboardFromApp'        => true,
            'driverOnboardAppMethod'            => 'button',
            'driverMustProvideOnboardDocuments' => true,
            'requiredOnboardDocuments'          => ['Driving licence', ' Insurance ', 'driving licence', '', 5],
        ])]);

        return $driver;
    }

    function covDriverTime_png(): string
    {
        return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';
    }
}

test('the documents asked for are named once each, and a driver who has sent none needs them', function () {
    $driver = covDriverTime_documentsWorld();

    expect(DriverDocuments::requirements($driver))->toBe([
        ['key' => 'driving-licence', 'name' => 'Driving licence'],
        ['key' => 'insurance', 'name' => 'Insurance'],
    ])
        ->and(DriverDocuments::key('???'))->toBe(md5('???'))
        ->and(DriverDocuments::findRequirement($driver, 'Driving Licence')['key'])->toBe('driving-licence')
        ->and(DriverDocuments::findRequirement($driver, 'insurance')['name'])->toBe('Insurance')
        ->and(DriverDocuments::findRequirement($driver, 'Passport'))->toBeNull();

    $documents = DriverDocuments::forDriver($driver);
    expect($documents[0])->toBe(['key' => 'driving-licence', 'name' => 'Driving licence', 'status' => 'missing', 'note' => null, 'submitted_at' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'file' => null])
        ->and(DriverDocuments::summary($driver, $documents))->toBe(['state' => 'needed', 'required' => 2, 'approved' => 0, 'submitted' => 0, 'rejected' => 0, 'missing' => 2, 'complete' => false, 'held' => true])
        ->and(DriverDocuments::holdsDriver($driver))->toBeTrue();
});

test('nothing asked: nothing to hold the driver for', function () {
    $driver = covDriverTime_documentsWorld('active');
    covDriverTime_Db::$connection->table('settings')->delete();

    expect(DriverDocuments::summary($driver))->toBe(['state' => 'none', 'required' => 0, 'approved' => 0, 'submitted' => 0, 'rejected' => 0, 'missing' => 0, 'complete' => true, 'held' => false])
        ->and(DriverDocuments::holdsDriver($driver))->toBeFalse();
});

test('a document is sent as a photo or a PDF, replaces the earlier copy, and is refused when unusable', function () {
    $driver = covDriverTime_documentsWorld();

    $first = DriverDocuments::submit($driver, 'Driving licence', 'data:image/png;base64,' . covDriverTime_png(), null, '/tmp/phone/IMG_0001.png');
    expect($first)->toBeInstanceOf(File::class)
        ->and($first->subject_uuid)->toBe('driver-1')
        ->and($first->type)->toBe('driver_document')
        ->and($first->caption)->toBe('Driving licence')
        ->and($first->original_filename)->toBe('IMG_0001.png')
        ->and($first->content_type)->toBe('image/png')
        ->and($first->meta)->toBe(['document_key' => 'driving-licence', 'document_name' => 'Driving licence', 'status' => 'submitted']);

    // Sent again: one current file for the document.
    $second = DriverDocuments::submit($driver, 'driving-licence', covDriverTime_png(), 'application/pdf');
    expect($second->original_filename)->toEndWith('.pdf')
        ->and(File::where('subject_uuid', 'driver-1')->pluck('uuid')->all())->toBe([$second->uuid]);

    $refusals = [
        ['Passport', covDriverTime_png(), null, 'That is not a document your organization asks for.'],
        ['Insurance', base64_encode('Just some words, not a photo.'), 'text/plain', 'Send a photo or a PDF.'],
        ['Insurance', '!!!', 'image/jpeg', 'The file did not arrive in one piece. Try again.'],
        ['Insurance', base64_encode(str_repeat('x', DriverDocuments::MAX_BYTES + 1)), 'image/jpeg', 'That file is too large. Keep it under 12 MB.'],
    ];
    foreach ($refusals as [$document, $data, $type, $message]) {
        expect(fn () => DriverDocuments::submit($driver, $document, $data, $type))->toThrow(InvalidArgumentException::class, $message);
    }

    $documents = DriverDocuments::forDriver($driver);
    expect($documents[0]['status'])->toBe('submitted')
        ->and($documents[0]['submitted_at'])->toBe('2026-06-03T10:00:00.000000Z')
        ->and($documents[0]['file']['url'])->toStartWith('https://files.test/storage/uploads/driver-documents/driver_one/driving-licence-')
        ->and($documents[0]['file']['content_type'])->toBe('application/pdf')
        ->and(DriverDocuments::summary($driver, $documents)['state'])->toBe('needed');
});

test('a photo is taken whatever the phone calls it: iOS\'s image/jpg, or no type at all', function () {
    $driver = covDriverTime_documentsWorld();

    // iOS's photo picker reports a JPEG as image/jpg.
    $aliased = DriverDocuments::submit($driver, 'Driving licence', covDriverTime_png(), 'image/jpg');
    // With no type, or a generic one, the file itself says what it is.
    $sniffed = DriverDocuments::submit($driver, 'Insurance', covDriverTime_png(), 'application/octet-stream');

    expect($aliased->content_type)->toBe('image/jpeg')
        ->and($aliased->original_filename)->toEndWith('.jpg')
        ->and($sniffed->content_type)->toBe('image/png')
        ->and(DriverDocuments::contentTypeOf('IMAGE/HEIF', ''))->toBe('image/heic')
        ->and(DriverDocuments::contentTypeOf(null, base64_decode(covDriverTime_png())))->toBe('image/png');
});

test('a file the disk will not take is not stored', function () {
    $driver = covDriverTime_documentsWorld();
    $disk   = new class {
        public function put(...$arguments)
        {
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

    expect(fn () => DriverDocuments::submit($driver, 'Insurance', covDriverTime_png(), 'image/png'))->toThrow(RuntimeException::class, 'The file could not be stored.');
});

test('dispatch sends a document back with a reason, approves the rest, and the last approval releases the driver', function () {
    $driver = covDriverTime_documentsWorld();
    covDriverTime_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Pat Dispatcher', 'company_uuid' => 'company-1']);
    $reviewer = User::where('uuid', 'user-dispatch')->first();

    DriverDocuments::submit($driver, 'Driving licence', covDriverTime_png(), 'image/png');
    DriverDocuments::submit($driver, 'Insurance', covDriverTime_png(), 'image/png');

    expect(fn () => DriverDocuments::review($driver, 'Insurance', 'maybe'))->toThrow(InvalidArgumentException::class, 'A document is either approved or rejected.')
        ->and(fn () => DriverDocuments::review($driver, 'Passport', 'approved'))->toThrow(InvalidArgumentException::class, 'The driver has not sent that document.')
        ->and(fn () => DriverDocuments::review($driver, 'Insurance', 'rejected', '  '))->toThrow(InvalidArgumentException::class, 'Say what is wrong');

    $sentBack = DriverDocuments::review($driver, 'Insurance', 'rejected', 'The photo is blurred', $reviewer);
    expect($sentBack['released'])->toBeFalse()
        ->and($sentBack['documents'][1])->toMatchArray(['status' => 'rejected', 'note' => 'The photo is blurred', 'reviewed_by' => 'Pat Dispatcher', 'reviewed_at' => '2026-06-03T10:00:00.000000Z'])
        ->and($sentBack['summary']['state'])->toBe('needed')
        ->and(covDriverTime_Db::$notified[0]['notification'])->toBeInstanceOf(DriverDocumentReviewed::class)
        ->and(covDriverTime_Db::$notified[0]['notification']->title)->toBe('Insurance needs another look')
        ->and(covDriverTime_Db::$notified[0]['notification']->message)->toBe('The photo is blurred');

    // An approved document cannot be sent again.
    DriverDocuments::review($driver, 'Driving licence', 'approved', null, $reviewer);
    expect(fn () => DriverDocuments::submit($driver, 'Driving licence', covDriverTime_png(), 'image/png'))->toThrow(InvalidArgumentException::class, 'already been approved');

    // Everything sent and waiting.
    DriverDocuments::submit($driver, 'Insurance', covDriverTime_png(), 'image/png');
    expect(DriverDocuments::summary($driver)['state'])->toBe('in_review');

    $released = DriverDocuments::review($driver, 'insurance', 'approved');
    expect($released['released'])->toBeTrue()
        ->and($released['summary'])->toMatchArray(['state' => 'approved', 'complete' => true, 'held' => false])
        ->and(covDriverTime_Db::$connection->table('drivers')->value('status'))->toBe('available')
        ->and(json_decode(covDriverTime_Db::$connection->table('drivers')->value('meta'), true))->toBe(['documents_approved_at' => '2026-06-03T10:00:00.000000Z'])
        ->and(end(covDriverTime_Db::$notified)['notification']->title)->toBe('You are cleared to drive');
});

test('a review stands when the driver cannot be told', function () {
    $driver = covDriverTime_documentsWorld('active');
    DriverDocuments::submit($driver, 'Insurance', covDriverTime_png(), 'image/png');
    covDriverTime_Db::fakeNotifications(new RuntimeException('push is down'));

    $result = DriverDocuments::review($driver, 'Insurance', 'approved');

    expect($result['released'])->toBeFalse()
        ->and($result['documents'][1]['status'])->toBe('approved')
        ->and(covDriverTime_Db::$reported[0]->getMessage())->toBe('push is down');
});

test('a document marked with an unknown status reads as submitted', function () {
    $file       = new File();
    $file->meta = ['status' => 'lost'];

    expect(DriverDocuments::statusOf($file))->toBe('submitted');
});

test('the review notification is worded for each decision, and goes to the push channels and the driver\'s list', function () {
    $driver = covDriverTime_documentsWorld();

    $approved = new DriverDocumentReviewed($driver, 'Insurance', 'approved');
    $released = new DriverDocumentReviewed($driver, 'Insurance', 'approved', null, true);
    $rejected = new DriverDocumentReviewed($driver, 'Insurance', 'rejected');

    expect($approved->title)->toBe('Insurance approved')
        ->and($approved->message)->toBe('Your Insurance has been approved.')
        ->and($released->title)->toBe('You are cleared to drive')
        ->and($released->message)->toBe('All your documents have been approved.')
        ->and($rejected->title)->toBe('Insurance needs another look')
        ->and($rejected->message)->toBe('Your organization sent it back. Open the app to send it again.')
        ->and($approved->via($driver))->toBe(['broadcast', NotificationChannels\Fcm\FcmChannel::class, NotificationChannels\Apn\ApnChannel::class, Fleetbase\Push\PushAppChannel::class, DriverInboxChannel::class])
        ->and($approved->via(null))->not->toContain(DriverInboxChannel::class)
        ->and($approved->broadcastType())->toBe('driver.document_reviewed')
        ->and(array_map(fn ($channel) => $channel->name, $approved->broadcastOn()))->toBe(['driver.driver-1', 'driver.driver_one'])
        ->and($approved->toArray())->toBe([
            'event' => 'driver.document_reviewed',
            'title' => 'Insurance approved',
            'body'  => 'Your Insurance has been approved.',
            'data'  => ['id' => 'driver_one', 'type' => 'driver_document_reviewed', 'document' => 'Insurance', 'decision' => 'approved', 'released' => false],
        ]);

    $broadcast = $approved->toBroadcast($driver);
    expect($broadcast->data['event'])->toBe('driver.document_reviewed')
        ->and($broadcast->data['data']['document'])->toBe('Insurance')
        ->and($broadcast->data['created_at'])->toBe('2026-06-03 10:00:00');

    // The push transports are not configured here; the delegation still runs.
    expect(covDriverTime_Db::attempt(fn () => $approved->toFcm($driver)))->toBeObject()
        ->and(covDriverTime_Db::attempt(fn () => $approved->toApn($driver)))->toBeObject();

    // The inbox channel keeps it for a driver, and skips anyone else.
    (new DriverInboxChannel())->send($driver, $approved);
    (new DriverInboxChannel())->send(new User(), $approved);
    expect(covDriverTime_Db::$connection->table('notifications')->count())->toBe(1)
        ->and(json_decode(covDriverTime_Db::$connection->table('notifications')->value('data'), true)['kind'])->toBe('document');
});

test('the documents endpoint lists and takes the driver\'s documents', function () {
    $driver     = covDriverTime_documentsWorld();
    $controller = new DriverDocumentController();

    expect($controller->index('driver_missing')->getStatusCode())->toBe(404)
        ->and($controller->store('driver_missing', new Request())->getStatusCode())->toBe(404);

    $index = $controller->index('driver_one');
    expect($index->getStatusCode())->toBe(200)
        ->and($index->getData(true)['summary']['missing'])->toBe(2);

    $noDocument = $controller->store('driver_one', new Request(['data' => covDriverTime_png()]));
    $noData     = $controller->store('driver_one', new Request(['document' => 'Insurance']));
    $refused    = $controller->store('driver_one', new Request(['document' => 'Passport', 'data' => covDriverTime_png()]));
    expect($noDocument->getStatusCode())->toBe(422)
        ->and($noDocument->getData(true)['error'])->toBe('Say which document this is.')
        ->and($noData->getData(true)['error'])->toBe('No file was sent.')
        ->and($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true)['error'])->toBe('That is not a document your organization asks for.');

    $stored = $controller->store('driver_one', new Request(['document' => 'Insurance', 'data' => covDriverTime_png(), 'content_type' => 'image/png', 'file_name' => 'insurance.png']));
    expect($stored->getStatusCode())->toBe(201)
        ->and($stored->getData(true)['documents'][1]['status'])->toBe('submitted')
        ->and($stored->getData(true)['documents'][1]['file']['original_filename'])->toBe('insurance.png');

    // Storage failing is a 500 the driver can retry.
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('files');
    $failed = $controller->store('driver_one', new Request(['document' => 'Insurance', 'data' => covDriverTime_png(), 'content_type' => 'image/png']));
    expect($failed->getStatusCode())->toBe(500)
        ->and($failed->getData(true)['error'])->toBe('The document could not be stored. Try again.');
});

test('a driver\'s own token reaches only their own documents, and another organization\'s driver is not found', function () {
    covDriverTime_documentsWorld();
    covDriverTime_Db::insert('users', ['uuid' => 'user-2', 'name' => 'Other']);
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-2', 'public_id' => 'driver_two', 'company_uuid' => 'company-1', 'user_uuid' => 'user-2']);
    covDriverTime_Db::insert('users', ['uuid' => 'user-3', 'name' => 'Elsewhere']);
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-3', 'public_id' => 'driver_three', 'company_uuid' => 'company-2', 'user_uuid' => 'user-3']);
    $controller = new DriverDocumentController();

    expect($controller->index('driver_three')->getStatusCode())->toBe(404)
        ->and(covDriverTime_Db::asPerson(fn () => $controller->index('driver_two')->getStatusCode()))->toBe(404)
        ->and(covDriverTime_Db::asPerson(fn () => $controller->index('driver_one')->getStatusCode()))->toBe(200);
});
