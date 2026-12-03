<?php

/*
 * The orders-delivery coverage tests share this harness: an in-memory database whose tables
 * are built from the models' own fillable columns and casts, plus fakes for the container
 * services the code under test reaches (events, notifications, storage, the queue).
 *
 * Every test file requires it once; Pest also loads it as a file of its own, so everything
 * it declares is guarded.
 */

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;

if (defined('COVORDERS_HARNESS')) {
    return;
}
define('COVORDERS_HARNESS', true);

/** What the harness's fakes saw: events raised, notifications sent, files stored, jobs queued. */
if (!class_exists('covOrders_Recorder', false)) {
    class covOrders_Recorder
    {
        public static array $events        = [];
        public static array $notifications = [];
        public static array $files         = [];
        public static array $mails         = [];
        public static array $reported      = [];
        public static bool $failEvents     = false;

        public static function reset(): void
        {
            static::$events                                     = [];
            static::$notifications                              = [];
            static::$files                                      = [];
            static::$mails                                      = [];
            static::$failEvents                                 = false;
            Fleetbase\TestSupport\DispatchRecorder::$dispatched = [];
            Fleetbase\TestSupport\DispatchRecorder::$failure    = null;
        }

        public static function eventClasses(): array
        {
            return array_map(fn ($event) => is_object($event) ? $event::class : (string) $event, static::$events);
        }
    }
}

/*
 * Laravel's event() helper comes with the foundation package, which this harness does not load.
 * Code calls it unqualified, so a function in the caller's namespace answers. Another test file
 * may have defined the same namespaced function first (with its own recorder); the constant
 * says whether these are ours, and assertions on raised events only run when they are.
 */
foreach (['Fleetbase\\FleetOps\\Support', 'Fleetbase\\FleetOps\\Flow', 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1', 'Fleetbase\\FleetOps\\Http\\Controllers\\Internal\\v1', 'Fleetbase\\FleetOps\\Jobs', 'Fleetbase\\FleetOps\\Observers', 'Fleetbase\\FleetOps\\Listeners'] as $covOrdersNamespace) {
    if (!function_exists($covOrdersNamespace . '\\event')) {
        eval('namespace ' . $covOrdersNamespace . '; function event($event = null, $payload = [], $halt = false) { \\covOrders_Recorder::$events[] = $event; if (\\covOrders_Recorder::$failEvents) { throw new \\RuntimeException("events down"); } return []; }');
        define('COVORDERS_OWNS_EVENT_' . strtoupper(str_replace('\\', '_', $covOrdersNamespace)), true);
    }
}
unset($covOrdersNamespace);
if (!function_exists('Fleetbase\\Observers\\event')) {
    eval('namespace Fleetbase\\Observers; function event($event = null, $payload = []) { return []; }');
}
if (!function_exists('Fleetbase\\Events\\logger')) {
    eval('namespace Fleetbase\\Events; function logger($message = null, array $context = []) { return new class { public function __call($m, $a) { return null; } }; }');
}
// The core File model hands a local file's url to asset(), which needs illuminate/foundation.
if (!function_exists('Fleetbase\\Models\\asset') && !function_exists('asset')) {
    eval('namespace Fleetbase\\Models; function asset($path, $secure = null) { return $path; }');
}
// Core's Auth reads auth()->user(), then the session; here nobody is signed in through a guard.
if (!function_exists('Fleetbase\\Support\\auth')) {
    eval('namespace Fleetbase\\Support; function auth() { return new class { public function user() { return null; } public function id() { return null; } }; }');
}
if (!function_exists('Fleetbase\\Support\\session')) {
    eval('namespace Fleetbase\\Support; function session($key = null, $default = null) { if ($key === null) { return new class { public function has($k) { return \\session($k) !== null; } public function get($k, $d = null) { return \\session($k, $d); } }; } return \\session($key, $default); }');
}
// The bootstrap's response() has no streamDownload; the console's controllers get it, and everything else as it was.
if (!function_exists('Fleetbase\\FleetOps\\Http\\Controllers\\Internal\\v1\\response')) {
    eval('namespace Fleetbase\\FleetOps\\Http\\Controllers\\Internal\\v1; function response(...$arguments) { if ($arguments) { return \\response()->make(...$arguments); } return new class { public function streamDownload($callback, $name = null, array $headers = [], $disposition = "attachment") { $response = new \\Symfony\\Component\\HttpFoundation\\StreamedResponse($callback, 200, $headers); $response->headers->set("Content-Disposition", $response->headers->makeDisposition($disposition, $name)); return $response; } public function __call($method, $arguments) { return \\response()->{$method}(...$arguments); } }; }');
}
// Without illuminate/pagination, Builder::paginate() needs the page resolvers; the page itself is bound in the container.
if (!class_exists('Illuminate\\Pagination\\Paginator')) {
    eval('namespace Illuminate\\Pagination; class Paginator { public static function resolveCurrentPage($pageName = "page", $default = 1) { $page = (int) \\request()->input($pageName, $default); return $page > 0 ? $page : $default; } public static function resolveCurrentPath($default = "/") { return $default; } }');
}
if (!class_exists('covOrders_Page', false)) {
    /** A page of results, as LengthAwarePaginator answers for it. */
    class covOrders_Page extends Illuminate\Support\Collection
    {
        /** The page size of the last page a query made (a mapped copy keeps the defaults). */
        public static ?int $lastPerPage = null;

        public function __construct($items = [], public int $pageTotal = 0, public int $perPage = 15, public int $page = 1, public array $options = [])
        {
            parent::__construct($items);
            if ($options) {
                static::$lastPerPage = $perPage;
            }
        }

        public function getCollection(): Illuminate\Database\Eloquent\Collection
        {
            return new Illuminate\Database\Eloquent\Collection($this->all());
        }

        public function total(): int
        {
            return $this->pageTotal;
        }

        public function currentPage(): int
        {
            return $this->page;
        }

        public function lastPage(): int
        {
            return max((int) ceil($this->pageTotal / max($this->perPage, 1)), 1);
        }
    }
}
if (!Illuminate\Support\Str::hasMacro('humanize')) {
    Illuminate\Support\Str::macro('humanize', fn ($value, $uppercase = true) => str_replace('_', ' ', Illuminate\Support\Str::snake((string) $value)));
}

if (!function_exists('covOrders_ownsEvents')) {
    /** Whether events raised from this namespace reach covOrders_Recorder. */
    function covOrders_ownsEvents(string $namespace = 'Fleetbase\\FleetOps\\Support'): bool
    {
        return defined('COVORDERS_OWNS_EVENT_' . strtoupper(str_replace('\\', '_', $namespace)));
    }
}

if (!class_exists('covOrders_ModelEvents', false)) {
    /**
     * Model events as Laravel runs them, without core's webhook and HTTP cache observers: they
     * build API resources of every saved row, which needs the whole application.
     */
    class covOrders_ModelEvents extends Dispatcher
    {
        public function listen($events, $listener = null)
        {
            if (is_string($listener) && (str_contains($listener, 'WebhookEventsObserver') || str_contains($listener, 'HttpCacheObserver'))) {
                return;
            }

            parent::listen($events, $listener);
        }
    }
}

/** The model classes whose tables the harness builds, with columns their code reads but does not fill. */
const covOrders_MODELS = [
    Fleetbase\FleetOps\Models\DeliveryAttempt::class      => [],
    Fleetbase\FleetOps\Models\Order::class                => ['payload_uuid', 'tracking_number_uuid', 'driver_assigned_uuid', 'vehicle_assigned_uuid', 'order_config_uuid', 'status', 'dispatched', 'dispatched_at', 'started', 'started_at', 'scheduled_at', 'customer_uuid', 'customer_type', 'facilitator_uuid', 'facilitator_type', 'meta', 'options', 'type'],
    Fleetbase\FleetOps\Models\Payload::class              => ['pickup_uuid', 'dropoff_uuid', 'return_uuid', 'current_waypoint_uuid', 'pickup_tracking_number_uuid', 'dropoff_tracking_number_uuid', 'meta', 'cod_amount', 'cod_currency', 'payment_method'],
    Fleetbase\FleetOps\Models\Place::class                => ['name', 'street1', 'street2', 'city', 'postal_code', 'country', 'phone', 'location', 'owner_uuid', 'owner_type', 'type', 'meta'],
    Fleetbase\FleetOps\Models\Waypoint::class             => ['payload_uuid', 'place_uuid', 'tracking_number_uuid', 'customer_uuid', 'customer_type', 'order', 'type', 'meta'],
    Fleetbase\FleetOps\Models\Entity::class               => [],
    Fleetbase\FleetOps\Models\Proof::class                => [],
    Fleetbase\FleetOps\Models\TrackingNumber::class       => [],
    Fleetbase\FleetOps\Models\TrackingStatus::class       => [],
    Fleetbase\FleetOps\Models\Driver::class               => ['user_uuid', 'vehicle_uuid', 'current_job_uuid', 'location', 'online', 'status'],
    Fleetbase\FleetOps\Models\Vehicle::class              => [],
    Fleetbase\FleetOps\Models\Contact::class              => [],
    Fleetbase\FleetOps\Models\Vendor::class               => [],
    Fleetbase\FleetOps\Models\WorkOrder::class            => [],
    Fleetbase\FleetOps\Models\Manifest::class             => ['driver_uuid', 'vehicle_uuid', 'status', 'scheduled_date', 'revision'],
    Fleetbase\FleetOps\Models\ManifestStop::class         => ['manifest_uuid', 'order_uuid', 'place_uuid', 'waypoint_uuid', 'role', 'status', 'sequence', 'locked', 'estimated_arrival_at'],
    Fleetbase\FleetOps\Models\ManifestEvent::class        => [],
    Fleetbase\FleetOps\Models\OrderConfig::class          => [],
    Fleetbase\FleetOps\Models\InspectionSubmission::class => [],
    Fleetbase\FleetOps\Models\InspectionForm::class       => [],
    Fleetbase\FleetOps\Models\Issue::class                => [],
    Fleetbase\FleetOps\Models\InspectionItemResult::class => [],
    Fleetbase\FleetOps\Models\InspectionLink::class       => [],
    Fleetbase\FleetOps\Models\AssetConnection::class      => ['connector_uuid', 'connector_type', 'connected_uuid', 'connected_type', 'disconnected_at'],
    Fleetbase\FleetOps\Models\Equipment::class            => [],
    Fleetbase\Models\File::class                          => ['disk', 'bucket', 'folder', 'path', 'size', 'file_size', 'subject_uuid', 'subject_type', 'key_uuid', 'key_type'],
    Fleetbase\Models\User::class                          => ['name', 'email', 'phone', 'type', 'status', 'company_uuid', 'avatar_uuid', 'timezone'],
    Fleetbase\Models\Company::class                       => ['name', 'currency', 'owner_uuid', 'options', 'timezone', 'country'],
    Fleetbase\Models\CompanyUser::class                   => [],
    Fleetbase\Models\ChatChannel::class                   => [],
    Fleetbase\Models\ChatParticipant::class               => [],
    Fleetbase\Models\ChatMessage::class                   => [],
    Fleetbase\Models\ChatReceipt::class                   => [],
    Fleetbase\Models\ChatAttachment::class                => [],
    Fleetbase\Models\ChatLog::class                       => [],
    Fleetbase\Models\CustomField::class                   => [],
    Fleetbase\Models\CustomFieldValue::class              => [],
    Fleetbase\Models\Setting::class                       => [],
    Fleetbase\Models\ScheduleItem::class                  => [],
];

if (!function_exists('covOrders_columnsFor')) {
    function covOrders_columnsFor(string $class, array $extra): array
    {
        try {
            $model = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $table = $model->getTable();
            $cols  = array_merge($model->getFillable(), array_keys($model->getCasts()), $extra);
        } catch (Throwable $e) {
            return [null, []];
        }

        return [$table, $cols];
    }
}

if (!function_exists('covOrders_db')) {
    /**
     * A fresh in-memory database with every table the bucket's code reads. `$more` adds tables
     * (or columns) as [table => [columns]].
     */
    function covOrders_db(array $more = []): SQLiteConnection
    {
        covOrders_Recorder::reset();

        $pdo           = new PDO('sqlite::memory:');
        $asStoredPoint = function ($wkt, $srid = 0, $axisOrder = null) {
            if (!preg_match('/POINT\s*\(\s*(-?[\d.]+)\s+(-?[\d.]+)\s*\)/i', (string) $wkt, $pair)) {
                return $wkt;
            }

            return pack('V', (int) $srid) . pack('C', 1) . pack('V', 1) . pack('d', (float) $pair[1]) . pack('d', (float) $pair[2]);
        };
        $pdo->sqliteCreateFunction('ST_PointFromText', $asStoredPoint);
        $pdo->sqliteCreateFunction('ST_GeomFromText', $asStoredPoint);
        $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(strval(...), $parts)));
        $connection = new SQLiteConnection($pdo);
        $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection, 'sandbox' => $connection, 'testing' => $connection]);
        $resolver->setDefaultConnection('mysql');
        EloquentModel::setConnectionResolver($resolver);
        EloquentModel::setEventDispatcher(new covOrders_ModelEvents());
        EloquentModel::clearBootedModels();

        covOrders_bindServices($connection);

        $tables = [];
        foreach (covOrders_MODELS as $class => $extra) {
            [$table, $cols] = covOrders_columnsFor($class, $extra);
            if ($table) {
                $tables[$table] = array_merge($tables[$table] ?? [], $cols);
            }
        }
        $tables['settings']     = array_merge($tables['settings'] ?? [], ['key', 'value']);
        $tables['activity_log'] = ['log_name', 'description', 'subject_type', 'subject_id', 'causer_type', 'causer_id', 'properties', 'event', 'batch_uuid'];
        foreach ($more as $table => $cols) {
            $tables[$table] = array_merge($tables[$table] ?? [], $cols);
        }

        $schema = $connection->getSchemaBuilder();
        foreach ($tables as $table => $cols) {
            $cols = array_values(array_unique(array_diff(array_merge(['_key', 'uuid', 'public_id', 'company_uuid', 'meta'], $cols), ['id', 'created_at', 'updated_at', 'deleted_at'])));
            $schema->create($table, function ($blueprint) use ($cols) {
                $blueprint->increments('id');
                foreach ($cols as $col) {
                    $blueprint->text($col)->nullable();
                }
                $blueprint->timestamp('created_at')->nullable();
                $blueprint->timestamp('updated_at')->nullable();
                $blueprint->timestamp('deleted_at')->nullable();
            });
        }

        session(['company' => 'company-1', 'user' => 'user-1']);

        return $connection;
    }
}

if (!function_exists('covOrders_container')) {
    /**
     * A container that answers environment() and hasDebugModeEnabled(), which core's URL and
     * error helpers ask. Everything bound so far is carried over.
     */
    function covOrders_container(): void
    {
        $current = Illuminate\Container\Container::getInstance();
        if (method_exists($current, 'hasDebugModeEnabled')) {
            return;
        }

        $replacement = new class extends Illuminate\Container\Container {
            public function environment(...$environments)
            {
                if (empty($environments)) {
                    return 'testing';
                }

                $checks = is_array($environments[0]) ? $environments[0] : $environments;

                return in_array('testing', $checks, true);
            }

            public function hasDebugModeEnabled()
            {
                return false;
            }

            public function runningInConsole()
            {
                return true;
            }
        };

        foreach (['bindings', 'instances', 'aliases', 'abstractAliases', 'resolved', 'extenders', 'tags', 'contextual', 'scopedInstances', 'reboundCallbacks', 'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks', 'beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
            if (!property_exists(Illuminate\Container\Container::class, $property)) {
                continue;
            }
            $reflection = new ReflectionProperty(Illuminate\Container\Container::class, $property);
            $reflection->setAccessible(true);
            if ($reflection->isInitialized($current)) {
                $reflection->setValue($replacement, $reflection->getValue($current));
            }
        }

        Illuminate\Container\Container::setInstance($replacement);
        Illuminate\Support\Facades\Facade::setFacadeApplication($replacement);
    }
}

if (!function_exists('covOrders_bindServices')) {
    function covOrders_bindServices(SQLiteConnection $connection): void
    {
        covOrders_container();
        $app    = app();
        $config = new Illuminate\Config\Repository([
            'activitylog' => ['enabled' => false, 'default_auth_driver' => null, 'default_log_name' => 'default', 'table_name' => 'activity_log', 'database_connection' => null, 'activity_model' => Spatie\Activitylog\Models\Activity::class],
            'api'         => ['cache' => ['enabled' => false]],
            'fleetbase'   => ['connection' => ['db' => 'mysql'], 'console' => ['host' => 'console.test', 'secure' => true]],
            'filesystems' => ['default' => 'local', 'disks' => ['local' => ['bucket' => 'covorders-bucket'], 's3' => ['bucket' => 's3-bucket']]],
            'fleetops'    => [],
            'services'    => [],
            'sms'         => ['guard' => ['enabled' => false]],
            'app'         => ['url' => 'https://app.test', 'name' => 'Fleetbase'],
            'queue'       => ['default' => 'sync'],
            'cache'       => ['default' => 'array'],
        ]);
        $app->instance('config', $config);
        $app->instance(Illuminate\Contracts\Config\Repository::class, $config);

        if (class_exists(Spatie\Activitylog\CauserResolver::class)) {
            $app->instance(Spatie\Activitylog\CauserResolver::class, new class extends Spatie\Activitylog\CauserResolver {
                public function __construct()
                {
                }

                public function resolve(EloquentModel|int|string|null $subject = null): ?EloquentModel
                {
                    return null;
                }
            });
        }

        $app->instance('db', new class($connection) {
            public function __construct(public SQLiteConnection $connection)
            {
            }

            public function connection($name = null): SQLiteConnection
            {
                return $this->connection;
            }

            public function raw($value)
            {
                return new Illuminate\Database\Query\Expression($value);
            }

            public function transaction(callable $callback, $attempts = 1)
            {
                return $callback($this->connection);
            }

            public function __call($method, $arguments)
            {
                return $this->connection->{$method}(...$arguments);
            }
        });
        Illuminate\Support\Facades\DB::clearResolvedInstance('db');
        $app->instance('db.schema', $connection->getSchemaBuilder());
        Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');

        $events = new class {
            public function dispatch($event, $payload = [], $halt = false)
            {
                covOrders_Recorder::$events[] = $event;

                return [];
            }

            public function until($event, $payload = [])
            {
                return null;
            }

            public function listen($events, $listener = null)
            {
            }

            public function hasListeners($event)
            {
                return false;
            }

            public function __call($method, $arguments)
            {
                return null;
            }
        };
        $app->instance('events', $events);
        $app->instance(Illuminate\Contracts\Events\Dispatcher::class, $events);
        Illuminate\Support\Facades\Event::clearResolvedInstance('events');

        $notifier = new class implements Illuminate\Contracts\Notifications\Dispatcher, Illuminate\Contracts\Notifications\Factory {
            public function send($notifiables, $notification)
            {
                foreach (is_iterable($notifiables) && !$notifiables instanceof EloquentModel ? $notifiables : [$notifiables] as $notifiable) {
                    covOrders_Recorder::$notifications[] = ['to' => $notifiable, 'notification' => $notification];
                }
            }

            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                $this->send($notifiables, $notification);
            }

            public function channel($name = null)
            {
                return null;
            }
        };
        $app->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $notifier);
        $app->instance(Illuminate\Notifications\ChannelManager::class, $notifier);
        Illuminate\Support\Facades\Notification::clearResolvedInstance(Illuminate\Notifications\ChannelManager::class);

        $disk = new class implements Illuminate\Contracts\Filesystem\Filesystem {
            public function put($path, $contents, $options = [])
            {
                covOrders_Recorder::$files[$path] = $contents;

                return true;
            }

            public function url($path)
            {
                return 'https://files.test/' . $path;
            }

            public function temporaryUrl($path, $expiration = null, array $options = [])
            {
                return 'https://files.test/' . $path . '?signed=1';
            }

            public function exists($path)
            {
                return isset(covOrders_Recorder::$files[$path]);
            }

            public function get($path)
            {
                return covOrders_Recorder::$files[$path] ?? null;
            }

            public function delete($paths)
            {
                foreach ((array) $paths as $path) {
                    unset(covOrders_Recorder::$files[$path]);
                }

                return true;
            }

            public function path($path)
            {
                return null;
            }

            public function readStream($path)
            {
                return null;
            }

            public function putFile($path, $file = null, $options = [])
            {
                return false;
            }

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                return false;
            }

            public function writeStream($path, $resource, array $options = [])
            {
                return false;
            }

            public function getVisibility($path)
            {
                return 'public';
            }

            public function setVisibility($path, $visibility)
            {
                return true;
            }

            public function prepend($path, $data)
            {
                return true;
            }

            public function append($path, $data)
            {
                return true;
            }

            public function copy($from, $to)
            {
                return true;
            }

            public function move($from, $to)
            {
                return true;
            }

            public function size($path)
            {
                return 0;
            }

            public function lastModified($path)
            {
                return 0;
            }

            public function files($directory = null, $recursive = false)
            {
                return [];
            }

            public function allFiles($directory = null)
            {
                return [];
            }

            public function directories($directory = null, $recursive = false)
            {
                return [];
            }

            public function allDirectories($directory = null)
            {
                return [];
            }

            public function makeDirectory($path)
            {
                return true;
            }

            public function deleteDirectory($directory)
            {
                return true;
            }

            public function __call($method, $arguments)
            {
                return null;
            }
        };
        $filesystem = new class($disk) {
            public function __construct(public $theDisk)
            {
            }

            public function disk($name = null)
            {
                return $this->theDisk;
            }

            public function __call($method, $arguments)
            {
                return $this->theDisk->{$method}(...$arguments);
            }
        };
        $app->instance('filesystem', $filesystem);
        Illuminate\Support\Facades\Storage::clearResolvedInstance('filesystem');

        $mailer = new class {
            public array $to = [];

            public function to($users)
            {
                $this->to = is_array($users) ? $users : [$users];

                return $this;
            }

            public function send($mailable)
            {
                covOrders_Recorder::$mails[] = ['to' => $this->to, 'mail' => $mailable];

                return null;
            }

            public function queue($mailable)
            {
                return $this->send($mailable);
            }

            public function raw($text, $callback)
            {
                $message = new class {
                    public array $to        = [];
                    public ?string $subject = null;

                    public function to($address)
                    {
                        $this->to[] = $address;

                        return $this;
                    }

                    public function subject($subject)
                    {
                        $this->subject = $subject;

                        return $this;
                    }

                    public function __call($method, $arguments)
                    {
                        return $this;
                    }
                };
                $callback($message);
                covOrders_Recorder::$mails[] = ['to' => $message->to, 'subject' => $message->subject, 'text' => $text];

                return null;
            }

            public function __call($method, $arguments)
            {
                return $this;
            }
        };
        $app->instance('mail.manager', $mailer);
        $app->instance('mailer', $mailer);
        Illuminate\Support\Facades\Mail::clearResolvedInstance('mail.manager');

        $app->instance('responsecache', new class {
            public function __call($method, $arguments)
            {
                return null;
            }
        });
        $app->instance('request', Illuminate\Http\Request::create('/'));
        // illuminate/pagination is not installed: a query's paginate() builds this page instead.
        $app->bind('Illuminate\\Pagination\\LengthAwarePaginator', fn ($app, array $parameters = []) => new covOrders_Page(...array_values($parameters)));
    }
}

if (!function_exists('covOrders_insert')) {
    /** A row, with a uuid and public id unless given; returns the row as inserted. */
    function covOrders_insert(string $table, array $row): array
    {
        $row = array_merge(['created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()], $row);
        EloquentModel::resolveConnection()->table($table)->insert($row);

        return $row;
    }
}

if (!function_exists('covOrders_call')) {
    /** Calls a protected method. */
    function covOrders_call(object|string $target, string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod($target, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke(is_object($target) ? $target : null, ...$arguments);
    }
}

if (!function_exists('covOrders_place')) {
    /** A place saved through its model, so its location is stored the way the spatial trait reads it back. */
    function covOrders_place(array $attributes): Fleetbase\FleetOps\Models\Place
    {
        $place = new Fleetbase\FleetOps\Models\Place();
        $place->forceFill(array_merge(['company_uuid' => 'company-1'], $attributes));
        $place->saveQuietly();

        return Fleetbase\FleetOps\Models\Place::where('uuid', $place->uuid)->first();
    }
}

if (!function_exists('covOrders_apiBody')) {
    /** A response's JSON body, from a real response or another suite's response() stub. */
    function covOrders_apiBody($response): array
    {
        if (method_exists($response, 'getContent')) {
            return (array) json_decode((string) $response->getContent(), true);
        }

        return (array) json_decode(json_encode($response->getData()), true);
    }
}

if (!function_exists('covOrders_apiKeepsData')) {
    /**
     * Whether the API controllers' response()->apiError() keeps the data beside the message.
     * Core's does; a stub another suite puts in the controllers' namespace may drop it.
     */
    function covOrders_apiKeepsData(): bool
    {
        if (!function_exists('Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\response')) {
            return true;
        }

        return array_key_exists('code', covOrders_apiBody(Fleetbase\FleetOps\Http\Controllers\Api\v1\response()->apiError('probe', 400, ['code' => 'probe'])));
    }
}

if (!function_exists('covOrders_apiOr')) {
    /** The value an apiError's data should carry, or null where the response drops the data. */
    function covOrders_apiOr(mixed $value): mixed
    {
        return covOrders_apiKeepsData() ? $value : null;
    }
}

if (!function_exists('covOrders_apiSame')) {
    /** [status, body] as expected, less the data where the response drops it. */
    function covOrders_apiSame(array $expected): array
    {
        return covOrders_apiKeepsData() ? $expected : [$expected[0], array_intersect_key($expected[1], ['error' => true])];
    }
}
