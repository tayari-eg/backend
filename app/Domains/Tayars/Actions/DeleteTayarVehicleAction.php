<?php

namespace App\Domains\Tayars\Actions;

use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\TayarWorkSession;
use App\Domains\Tayars\Models\Vehicle;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteTayarVehicleAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * A deadlock is tried again; the locks are taken in the order SwitchAppModeAction takes them (tayar profile, user).
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(private GoOfflineAction $goOffline) {}

    /**
     * Deletes the vehicle with its files and work sessions. The tayar can't work without one, so goes offline and a
     * reviewed application goes back to pending until a new vehicle is added and approved.
     *
     * @throws ValidationException (errors.vehicle) when an order was offered to or taken with the vehicle
     */
    public function handle(Vehicle $vehicle): void
    {
        try {
            DB::transaction(function () use ($vehicle): void {
                $profile = TayarProfile::query()->lockForUpdate()->findOrFail($vehicle->tayar_profile_id);
                User::query()->lockForUpdate()->findOrFail($profile->user_id);
                $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);
                $sessionIds = TayarWorkSession::query()->where('vehicle_id', $vehicle->id)->select('id');

                if (OrderOffer::query()->whereIn('work_session_id', $sessionIds)->exists()
                    || Order::withTrashed()->whereIn('work_session_id', $sessionIds)->exists()) {
                    throw $this->hasHistory();
                }

                $this->goOffline->handle($profile);
                $profile->returnToPendingReview();
                $profile->save();

                TayarWorkSession::query()->where('vehicle_id', $vehicle->id)->delete();
                $vehicle->deleteWithFilesAfterCommit();
            }, self::MAX_ATTEMPTS);
        } catch (QueryException $exception) {
            // An offer or an order saved at the same moment holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->hasHistory();
        }
    }

    private function hasHistory(): ValidationException
    {
        return ValidationException::withMessages(['vehicle' => __('admin.vehicle_has_history')]);
    }
}
