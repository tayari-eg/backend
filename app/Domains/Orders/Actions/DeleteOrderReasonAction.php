<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Models\OrderReason;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteOrderReasonAction
{
    /**
     * SQLSTATE codes for a foreign key violation on MySQL (23000) and PostgreSQL (23503).
     */
    private const array FOREIGN_KEY_VIOLATIONS = ['23000', '23503'];

    /**
     * @throws ValidationException when an order uses the reason
     */
    public function handle(OrderReason $reason): void
    {
        try {
            DB::transaction(function () use ($reason): void {
                $reason = OrderReason::query()->lockForUpdate()->findOrFail($reason->id);

                if ($reason->cancelledOrders()->exists() || $reason->notDeliveredOrders()->exists()) {
                    throw $this->inUse();
                }

                $reason->delete();
            });
        } catch (QueryException $exception) {
            // An order ended at the same moment still holds the foreign key.
            if (! in_array((string) $exception->getCode(), self::FOREIGN_KEY_VIOLATIONS, true)) {
                throw $exception;
            }

            throw $this->inUse();
        }
    }

    private function inUse(): ValidationException
    {
        return ValidationException::withMessages(['order_reason' => __('admin.order_reason_in_use')]);
    }
}
