<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\FleetOps\Exceptions\CustomerUserConflictException;
use Fleetbase\FleetOps\Exceptions\UserAlreadyExistsException;
use Fleetbase\FleetOps\Support\ProfileAccountManager;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Models\UserDevice;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasCustomFields;
use Fleetbase\Traits\HasInternalId;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Fleetbase\Traits\SendsWebhooks;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\CausesActivity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Contact extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasApiModelCache;
    use HasMetaAttributes;
    use HasInternalId;
    use TracksApiCredential;
    use Searchable;
    use SendsWebhooks;
    use HasSlug;
    use LogsActivity;
    use CausesActivity;
    use Notifiable;
    use HasCustomFields;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'contacts';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'contact';

    /**
     * The attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['name', 'email', 'phone'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        '_key',
        'public_id',
        'internal_id',
        'company_uuid',
        'user_uuid',
        'place_uuid',
        'photo_uuid',
        'name',
        'title',
        'email',
        'phone',
        'type',
        'notes',
        'meta',
        'slug',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'meta' => Json::class,
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['photo_url'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = ['photo'];

    /**
     * Filterable attributes/parameters.
     *
     * @var array
     */
    protected $filterParams = ['place_uuid', 'customer_type', 'facilitator_type', 'place'];

    /**
     * The session-agnostic columns for the model.
     *
     * @var array
     */
    protected $sessionAgnosticColumns = ['user_uuid'];

    /**
     * Accounts whose holder has just signed in with them, which a customer
     * contact of any organization may link (see withVerifiedCustomerAccount()).
     *
     * @var array<int, string>
     */
    protected static array $verifiedCustomerAccounts = [];

    /**
     * Get the activity log options for the model.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['*'])->logOnlyDirty();
    }

    /**
     * Get the options for generating the slug.
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\Company::class, 'company_uuid');
    }

    public function anyUser(): BelongsTo|Builder
    {
        return $this->belongsTo(User::class, 'user_uuid');
    }

    /**
     * The contact's login account: a managed `contact`/`customer` account, or a
     * team member's account linked by email or phone.
     */
    public function user(): BelongsTo|Builder
    {
        return $this->belongsTo(User::class, 'user_uuid');
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\File::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'place_uuid');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class, 'user_uuid', 'user_uuid');
    }

    public function places(): HasMany
    {
        return $this->hasMany(Place::class, 'owner_uuid');
    }

    public function facilitatorOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'facilitator_uuid', 'uuid');
    }

    public function customerOrders(): HasMany|Builder
    {
        return $this->hasMany(Order::class, 'customer_uuid')->whereNull('deleted_at')->withoutGlobalScopes();
    }

    public function files(): HasMany
    {
        return $this->hasMany(\Fleetbase\Models\File::class, 'subject_uuid')->latest();
    }

    /**
     * Specifies the user's FCM tokens.
     */
    public function routeNotificationForFcm(): array
    {
        return UserDevice::installTokens($this->devices, 'android');
    }

    /**
     * Specifies the user's APNS tokens.
     */
    public function routeNotificationForApn(): array
    {
        return UserDevice::installTokens($this->devices, 'ios');
    }

    /**
     * The devices that registered with a push app, for the PushAppChannel.
     */
    public function routeNotificationForPushApp()
    {
        return collect($this->devices)->filter(fn ($device) => !empty($device->push_app_uuid))->values();
    }

    /**
     * The attribute to route notifications to.
     */
    public function routeNotificationForTwilio(): ?string
    {
        return $this->phone;
    }

    public function setPhoneAttribute(?string $value)
    {
        $this->attributes['phone'] = is_string($value) ? Utils::formatPhoneNumber($value) : $value;
    }

    /**
     * Get avatar URL attribute.
     */
    public function getPhotoUrlAttribute(): string
    {
        return data_get($this, 'photo.url', 'https://s3.ap-southeast-1.amazonaws.com/flb-assets/static/no-avatar.png');
    }

    /**
     * The number of orders by this user.
     */
    public function getCustomerOrdersCountAttribute(): int
    {
        return $this->customerOrders()->count();
    }

    /**
     * Determines if user is a customer.
     */
    public function getIsCustomerAttribute(): bool
    {
        return $this->type === 'customer';
    }

    /**
     * Determines if this contact is a Fleet-Ops customer.
     */
    public function isCustomer(): bool
    {
        return $this->type === 'customer';
    }

    /**
     * Creates a new contact from an import row.
     */
    public static function createFromImport(array $row, bool $saveInstance = false, string $type = 'contact'): Contact
    {
        // Filter array for null key values
        $row = array_filter($row);

        // Get contact columns
        $name  = Utils::or($row, ['name', 'full_name', 'first_name', 'contact', 'person']);
        $phone = Utils::or($row, ['phone', 'mobile', 'phone_number', 'number', 'cell', 'cell_phone', 'mobile_number', 'contact_number', 'tel', 'telephone', 'telephone_number']);
        $email = Utils::or($row, ['email', 'email_address']);

        // Create contact
        $contact = new static([
            'company_uuid' => session('company'),
            'name'         => $name,
            'phone'        => Utils::fixPhone($phone),
            'email'        => $email,
            'type'         => $type,
        ]);

        if ($saveInstance === true) {
            $contact->save();
        }

        return $contact;
    }

    /**
     * Creates a new user from the given contact without sending an organization invitation.
     *
     * This method first checks if a user with the same email or phone number as the contact already exists.
     * If such a user exists, it throws a UserAlreadyExistsException. Otherwise, it proceeds to create a new
     * user record using the contact's details, assigns the user to the contact's company, and links the
     * user to the contact.
     *
     * @param Contact $contact    the contact instance from which the user should be created
     * @param bool    $sendInvite Deprecated and ignored. Contact and customer users do not receive organization invitations.
     *
     * @return User the newly created user instance
     *
     * @throws UserAlreadyExistsException if a user with the same email or phone number already exists
     */
    public static function createUserFromContact(Contact $contact, bool $sendInvite = false, bool $update = false): User
    {
        $contact->loadMissing('company');

        $user = ProfileAccountManager::resolveForProfile(
            $contact->company_uuid,
            $contact->isCustomer() ? 'customer' : 'contact',
            $contact->name,
            $contact->email,
            $contact->phone,
            ['timezone' => $contact->company->timezone ?? null]
        );

        // Set user to contact
        $contact->setAttribute('user_uuid', $user->uuid);
        if ($update) {
            $contact->update(['user_uuid' => $user->uuid]);
        }

        $contact->setRelation('user', $user);

        return $user;
    }

    /**
     * Normalize the linked user for a customer contact.
     */
    public function normalizeCustomerUser(?User $user = null, bool $quiet = false): ?User
    {
        if (!$this->isCustomer()) {
            return $user;
        }

        $user ??= $this->getUser();
        if (!$user) {
            return null;
        }

        $this->assertCustomerUserCanBeAssigned($user);

        // A team member's account keeps its own organization role
        if (ProfileAccountManager::isStaffAccount($user)) {
            $this->setRelation('user', $user);

            return $user;
        }

        $this->assertCustomerAccountBelongsToOrganization($user);

        $this->loadMissing('company');
        if ($this->company) {
            $companyUser = CompanyUser::firstOrCreate(
                [
                    'company_uuid' => $this->company->uuid,
                    'user_uuid'    => $user->uuid,
                ],
                [
                    'company_uuid' => $this->company->uuid,
                    'user_uuid'    => $user->uuid,
                    'status'       => $user->status ?? 'active',
                ]
            );
            $user->forceFill(['company_uuid' => $this->company->uuid])->saveQuietly();
            $user->setRelation('companyUser', $companyUser);

            if ($companyUser) {
                $companyUser->assignSingleRole('Fleet-Ops Customer');
            }
        }

        $this->setRelation('user', $user);

        return $user;
    }

    /**
     * Repair a historical customer contact and its linked user.
     */
    public function repairCustomerTypeInvariant(bool $quiet = false): ?User
    {
        if (!$this->isCustomer()) {
            return $this->getUser();
        }

        $user = $this->getUser();
        if (!$user && ($this->email || $this->phone)) {
            if ($quiet) {
                $this->loadMissing('company');
                $user = User::create([
                    'company_uuid' => $this->company_uuid,
                    'name'         => $this->name,
                    'email'        => $this->email,
                    'phone'        => $this->phone ? Utils::formatPhoneNumber($this->phone) : null,
                    'username'     => Str::slug($this->name . '_' . Str::random(4), '_'),
                    'password'     => Str::random(),
                    'timezone'     => $this->company->timezone ?? date_default_timezone_get(),
                    'status'       => 'pending',
                ]);
                $user->forceFill(['type' => 'customer'])->saveQuietly();
                $this->forceFill(['user_uuid' => $user->uuid])->saveQuietly();
                $this->invalidateApiCache();
            } else {
                $user = $this->createUser();
            }
        }

        return $this->normalizeCustomerUser($user, $quiet);
    }

    /**
     * Assigns a user to the contact's company without sending an organization invitation.
     *
     * This method performs the following actions:
     * 1. Associates the provided user with the current company, assigning them a role based on the
     *    company's type (e.g., 'Fleet-Ops Customer' or 'Fleet-Ops Contact').
     * 2. If the user is of type 'customer', assigns the 'Fleet-Ops Customer' role specifically.
     * 3. Updates the current entity's `user_uuid` to reference the assigned user.
     *
     * @param User $user       the user to be assigned to the company
     * @param bool $sendInvite Deprecated and ignored. Contact and customer users do not receive organization invitations.
     *
     * @return self returns the current instance to allow method chaining
     *
     * @throws \Exception if an error occurs during user assignment
     */
    public function assignUser(User $user, bool $sendInvite = false): self
    {
        // Load company
        $this->loadMissing('company');

        if ($this->isCustomer()) {
            $this->assertCustomerUserCanBeAssigned($user);

            $existingUserContact = static::where(['user_uuid' => $user->uuid, 'company_uuid' => $this->company_uuid])
                ->whereNot('uuid', $this->uuid)
                ->whereHas('user')
                ->first();

            if ($existingUserContact) {
                throw new UserAlreadyExistsException('User already exists, try to assigning the user to this contact.', $user);
            }
        }

        // Assign to company without triggering core organization invitations.
        static::assignUserToContactCompany($this, $user);

        // Get the company user instance
        $companyUser = $user->getCompanyUser($this->company);

        // A team member's account keeps its own organization role
        if ($companyUser && ProfileAccountManager::isManagedAccount($user)) {
            $companyUser->assignSingleRole($this->isCustomer() ? 'Fleet-Ops Customer' : 'Fleet-Ops Contact');
        }

        // Set user to contact
        $this->update(['user_uuid' => $user->uuid]);

        $this->setRelation('user', $user);

        return $this;
    }

    public function assertCustomerIdentityIsAvailable(): void
    {
        if (!$this->isCustomer()) {
            return;
        }

        $assignedUser = $this->getAssignedUserWithoutTypeScope();
        if ($assignedUser) {
            $this->assertCustomerUserCanBeAssigned($assignedUser);
        }

        $matchedUser = $this->findExistingUserByIdentity();
        if ($matchedUser && $matchedUser->uuid !== $this->user_uuid) {
            $this->assertCustomerUserCanBeAssigned($matchedUser);
        }
    }

    public function assertCustomerUserCanBeAssigned(User $user): void
    {
        if ($user->type === 'customer') {
            return;
        }

        // A team member of the organization can hold a customer profile
        if (ProfileAccountManager::isStaffAccount($user) && ProfileAccountManager::isCompanyMember($user, $this->company_uuid)) {
            return;
        }

        throw new CustomerUserConflictException(static::customerUserConflictMessage($user), $user);
    }

    /**
     * Refuse a customer account that another organization holds. The account
     * can be linked when it is already a member of the contact's organization,
     * when it belongs to no organization, or when its holder has just signed in
     * with it (see withVerifiedCustomerAccount()). An account picked by uuid
     * from the console or an API payload is none of these.
     *
     * @throws CustomerUserConflictException
     */
    public function assertCustomerAccountBelongsToOrganization(User $user): void
    {
        if (ProfileAccountManager::isCompanyMember($user, $this->company_uuid)
            || in_array($user->uuid, static::$verifiedCustomerAccounts, true)
            || ProfileAccountManager::isUnowned($user)) {
            return;
        }

        throw new CustomerUserConflictException('This user account cannot be used for a customer account.', $user);
    }

    /**
     * Run the callback with the account allowed to be linked to a customer
     * contact of any organization. Use it only once the account holder has
     * proven they own the account, by password or a sign-in code; never for an
     * account named by a console user or an API client.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     *
     * @return TReturn
     */
    public static function withVerifiedCustomerAccount(User $user, callable $callback): mixed
    {
        static::$verifiedCustomerAccounts[] = $user->uuid;

        try {
            return $callback();
        } finally {
            array_pop(static::$verifiedCustomerAccounts);
        }
    }

    public static function customerUserConflictMessage(?User $user = null): string
    {
        $field = $user?->email ? 'email' : ($user?->phone ? 'phone number' : 'user account');

        if (ProfileAccountManager::isManagedAccount($user)) {
            return 'This ' . $field . ' is already used by a ' . $user->type . ' and cannot be used for a customer account.';
        }

        return 'This ' . $field . ' belongs to an existing staff user and cannot be used for a customer account.';
    }

    private function findExistingUserByIdentity(): ?User
    {
        if (!$this->email && !$this->phone) {
            return null;
        }

        return User::where(function ($query) {
            $query->where('company_uuid', $this->company_uuid)
                ->orWhereHas('companyUsers', function ($query) {
                    $query->where('company_uuid', $this->company_uuid);
                });
        })
            ->where(function ($query) {
                if ($this->email) {
                    $query->where('email', $this->email);
                }

                if ($this->phone) {
                    $method = $this->email ? 'orWhere' : 'where';
                    $query->{$method}('phone', Utils::formatPhoneNumber($this->phone));
                }
            })
            ->whereNull('deleted_at')
            ->first();
    }

    private function getAssignedUserWithoutTypeScope(): ?User
    {
        if (!Str::isUuid($this->user_uuid)) {
            return null;
        }

        return User::where('uuid', $this->user_uuid)->first();
    }

    /**
     * Push the contact's changed proxy fields (name, email, phone, timezone) to
     * its login account. A team member's account only takes the name.
     *
     * @throws \Fleetbase\FleetOps\Exceptions\ProfileIdentityConflictException
     */
    public function syncWithUser(): bool
    {
        // A new contact's account was just resolved from these values
        if (!$this->exists) {
            return false;
        }

        $updates = [];
        foreach (['name', 'email', 'phone', 'timezone'] as $field) {
            if ($this->isDirty($field)) {
                $updates[$field] = $this->{$field};
            }
        }

        if (empty($updates)) {
            return false;
        }

        return ProfileAccountManager::syncProxyFields($this->getUser(), $updates, $this->company_uuid);
    }

    /**
     * Creates a new user from the current contact instance without sending an organization invitation.
     *
     * This method is a wrapper around the createUserFromContact method.
     *
     * @param bool $sendInvite Deprecated and ignored. Contact and customer users do not receive organization invitations.
     *
     * @return User the newly created user instance
     */
    public function createUser(bool $sendInvite = false): User
    {
        return static::createUserFromContact($this, $sendInvite);
    }

    /**
     * Deletes the contact's assosciated user.
     */
    public function deleteUser(): ?bool
    {
        $user = $this->getUser();
        if (!ProfileAccountManager::isManagedAccount($user)) {
            return false;
        }

        ProfileAccountManager::releaseForProfile($user, $this->company_uuid);

        return $user->trashed();
    }

    public function getUser(): ?User
    {
        $this->loadMissing('user');
        if ($this->user) {
            return $this->user;
        }

        if (Str::isUuid($this->user_uuid)) {
            return User::where('uuid', $this->user_uuid)->first();
        }

        return null;
    }

    public function hasUser(): bool
    {
        $user = $this->getUser();

        return Str::isUuid($this->user_uuid) || $user instanceof User;
    }

    public function doesntHaveUser(): bool
    {
        return !$this->hasUser();
    }

    private static function assignUserToContactCompany(Contact $contact, User $user): ?CompanyUser
    {
        $contact->loadMissing('company');

        if (!$contact->company) {
            return null;
        }

        ProfileAccountManager::copyAccountToSandbox($user, $contact->company->uuid);

        $role        = $contact->isCustomer() ? 'Fleet-Ops Customer' : 'Fleet-Ops Contact';
        $companyUser = $contact->company->addUser($user, $role);

        $user->forceFill(['company_uuid' => $contact->company->uuid])->saveQuietly();
        $user->setRelation('companyUser', $companyUser);

        return $companyUser;
    }

    /**
     * Everyone who is not a customer: what the Contacts page lists. Customers have a page
     * of their own; any other type (or none) the API gave a contact belongs with contacts.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function excludeCustomers($query)
    {
        return $query->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', 'customer'));
    }

    /**
     * The vendors this contact is personnel of.
     */
    public function vendorMemberships(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VendorPersonnel::class, 'contact_uuid', 'uuid');
    }
}
