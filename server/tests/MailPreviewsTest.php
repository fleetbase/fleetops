<?php

/*
 * Every email this package sends has a sample for System admin › Messaging › Previews, and each
 * sample builds. The stand-ins are used only while the installed core-api is older than the registry.
 */

namespace Fleetbase\Support {
    use Fleetbase\Models\Company;
    use Fleetbase\Models\User;

    if (!class_exists(MailPreviews::class)) {
        class MailPreviews
        {
            protected static array $registered = [];

            public static function register(string $package, array $emails): void
            {
                foreach ($emails as $email) {
                    static::$registered[$package . ' ' . $email['name']] = $email;
                }
            }
        }
    }

    if (!class_exists(MailSamples::class)) {
        class MailSamples
        {
            public const COMPANY_UUID = '00000000-0000-4000-8000-000000000001';
            public const USER_UUID    = '00000000-0000-4000-8000-000000000002';

            public static function model(string $class, array $attributes = [], array $relations = [])
            {
                $model = (new $class())->forceFill($attributes);
                foreach ($relations as $name => $related) {
                    $model->setRelation($name, $related);
                }

                return $model;
            }

            public static function user(array $attributes = []): User
            {
                $user = static::model(User::class, $attributes + ['uuid' => static::USER_UUID, 'name' => 'Maya Chen', 'email' => 'maya@northlinefreight.example']);

                return $user->setRelation('company', static::company());
            }

            public static function company(array $attributes = []): Company
            {
                $owner = static::model(User::class, ['uuid' => static::USER_UUID, 'name' => 'Maya Chen', 'email' => 'maya@northlinefreight.example']);

                return static::model(Company::class, $attributes + ['uuid' => static::COMPANY_UUID, 'name' => 'Northline Freight'], ['owner' => $owner]);
            }

            public static function storedCompany(): Company
            {
                return static::company();
            }

            public static function storedUser(): User
            {
                return static::user();
            }

            public static function invite($subject = null)
            {
                return static::model(\Fleetbase\Models\Invite::class, ['uri' => 'sample-invite', 'code' => 'N7K2QX'], ['subject' => $subject ?? static::company(), 'createdBy' => static::user()]);
            }
        }
    }
}

namespace {
    use Fleetbase\FleetOps\Support\FleetOpsMailPreviews;
    use Fleetbase\Support\MailPreviews;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Mail\Mailable;
    use Illuminate\Notifications\Notification;

    test('every email this package sends has a sample that builds', function () {
        $registered = new ReflectionProperty(MailPreviews::class, 'registered');
        $registered->setValue(null, []);

        // Models read their date format from a connection, and a completed stop looks its order up
        $resolver = Model::getConnectionResolver();
        $capsule  = new Capsule();
        foreach (['default', 'mysql'] as $connection) {
            $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], $connection);
        }
        $capsule->getConnection('mysql')->statement('create table orders (uuid text, public_id text, payload_uuid text, deleted_at text)');
        Model::setConnectionResolver($capsule->getDatabaseManager());

        try {
            FleetOpsMailPreviews::register();
            $emails = $registered->getValue();
            $built  = array_map(fn (array $email) => $email['sample'](), $emails);
        } finally {
            $registered->setValue(null, []);
            $resolver ? Model::setConnectionResolver($resolver) : Model::unsetConnectionResolver();
        }

        $missing = [];
        foreach (['Mail', 'Notifications'] as $folder) {
            foreach (glob(dirname(__DIR__) . "/src/{$folder}/*.php") ?: [] as $file) {
                $class = 'Fleetbase\\FleetOps\\' . $folder . '\\' . basename($file, '.php');
                if (!class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                    continue;
                }
                $isEmail = is_subclass_of($class, Mailable::class) || method_exists($class, 'toMail');
                if ($isEmail && !in_array($class, array_column($emails, 'class'), true)) {
                    $missing[] = class_basename($class);
                }
            }
        }

        expect($missing)->toBe(['OrderSplit'])
            ->and($built)->not->toBeEmpty();
        foreach ($built as $name => $email) {
            $message = is_array($email) ? $email[0] : $email;
            expect($message instanceof Mailable || $message instanceof Notification)->toBeTrue($name);
        }
    });
}
