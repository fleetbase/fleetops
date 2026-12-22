<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Notifications\DriverAccountDeleted;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Company;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\User;
use Fleetbase\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A driver deleting their own account from the Navigator app (App Store
 * guideline 5.1.1(v): an app that signs people in lets them delete the account).
 *
 *   DELETE /v1/drivers/me   { confirm: "DELETE" }
 *
 * Only the driver's own token reaches it; an organization's API key cannot
 * delete a driver this way (it has DELETE /v1/drivers/{id}). It:
 *
 *   - soft-deletes the driver profile in the organization signed in to (the
 *     driver observer unassigns their orders and closes their duty period),
 *   - removes the person's membership of that organization,
 *   - soft-deletes the person's user account when they belong to no other
 *     organization, along with their push devices,
 *   - revokes every token the person holds, so each signed-in device signs out,
 *   - tells the organization's administrators.
 *
 * The owner of the organization and system administrators are refused: deleting
 * them would leave the organization without an owner or the instance without
 * an administrator, which is not a decision to make from a driver app.
 */
class DriverAccountController extends Controller
{
    use ResolvesOwnDriver;

    public const CONFIRMATION = 'DELETE';

    public function destroy(Request $request)
    {
        if (!static::callerIsPerson()) {
            return response()->apiError('Only a driver signed in with their own account can delete it.', 403);
        }

        if ($request->input('confirm') !== static::CONFIRMATION) {
            return response()->apiError('Send confirm: "' . static::CONFIRMATION . '" to delete the account.', 422);
        }

        $user    = User::where('uuid', session('user'))->first();
        $company = Company::where('uuid', session('company'))->first();
        $driver  = static::callerDriver();

        if (!$user || !$company || !$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        if ($user->isAdmin()) {
            return response()->apiError('A system administrator\'s account cannot be deleted from the driver app.', 403);
        }

        if ($company->owner_uuid === $user->uuid) {
            return response()->apiError('You own this organization. Transfer ownership in the Console before deleting your account.', 409);
        }

        // Captured before anything is deleted: the notification outlives the rows.
        $driverId    = $driver->public_id ?? $driver->uuid;
        $driverName  = $driver->name ?? $user->name;
        $driverEmail = $user->email;
        $driverPhone = $driver->phone ?? $user->phone;
        $admins      = $this->administrators($company, $user);

        $userDeleted = DB::transaction(function () use ($driver, $user, $company) {
            // Through the model, so DriverObserver unassigns orders, closes the duty
            // period and releases a managed login account it alone used.
            $driver->delete();

            CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->delete();

            $user            = User::withTrashed()->where('uuid', $user->uuid)->first();
            $otherMembership = CompanyUser::where('user_uuid', $user->uuid)->where('company_uuid', '!=', $company->uuid)->first();

            if ($otherMembership) {
                // Still a member elsewhere: sign in there next time, not here.
                if ($user->company_uuid === $company->uuid) {
                    $user->update(['company_uuid' => $otherMembership->company_uuid]);
                }
            } else {
                if (!$user->trashed()) {
                    $user->delete();
                }
                UserDevice::where('user_uuid', $user->uuid)->delete();
            }

            \Fleetbase\FleetOps\Support\DriverSessions::revoke($user, \Fleetbase\FleetOps\Support\DriverSessions::ACCOUNT_DELETED);

            return $user->trashed();
        });

        $notification = new DriverAccountDeleted($driverId, $driverName, $driverEmail, $driverPhone, (string) $company->name, $userDeleted);
        foreach ($admins as $admin) {
            try {
                $admin->notify($notification);
            } catch (\Throwable $e) {
                // The account is gone either way; a mail failure must not say otherwise.
                Log::warning('Could not notify an administrator of a deleted driver account', ['error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'deleted'      => true,
            'driver'       => $driverId,
            'user_deleted' => $userDeleted,
        ]);
    }

    /**
     * The organization's owner and every member holding its Administrator role,
     * other than the person leaving.
     */
    protected function administrators(Company $company, User $leaving): Collection
    {
        $admins = collect();

        if ($company->owner_uuid && $company->owner_uuid !== $leaving->uuid) {
            $owner = User::where('uuid', $company->owner_uuid)->first();
            if ($owner) {
                $admins->push($owner);
            }
        }

        CompanyUser::where('company_uuid', $company->uuid)
            ->where('user_uuid', '!=', $leaving->uuid)
            ->get()
            ->each(function (CompanyUser $member) use ($admins) {
                try {
                    if (!$member->hasRole('Administrator')) {
                        return;
                    }
                } catch (\Throwable $e) {
                    return;
                }
                $user = User::where('uuid', $member->user_uuid)->first();
                if ($user) {
                    $admins->push($user);
                }
            });

        return $admins->unique('uuid')->values();
    }
}
