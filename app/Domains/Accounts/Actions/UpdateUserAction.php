<?php

namespace App\Domains\Accounts\Actions;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateUserAction
{
    /**
     * Staff change an account's details. A new phone counts as verified (staff vouch for it, and login needs a verified
     * phone); a new email does not.
     *
     * @param  array{name?: string, phone?: string, email?: string|null, locale?: string}  $attributes
     *
     * @throws ValidationException when another account took the phone or the email after validation
     */
    public function handle(User $user, array $attributes): User
    {
        $user->fill($attributes);

        if ($user->isDirty('phone')) {
            $user->phone_verified_at = now();
        }

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        try {
            // A savepoint when nested, so a failed update doesn't abort an outer PostgreSQL transaction.
            DB::transaction(fn (): bool => $user->save());
        } catch (UniqueConstraintViolationException) {
            // The request rule passed before another account saved the same phone or email.
            throw ValidationException::withMessages(User::query()->where('phone', $user->phone)->whereKeyNot($user->id)->exists()
                ? ['phone' => __('admin.phone_belongs_to_account')]
                : ['email' => __('validation.unique', ['attribute' => __('validation.attributes.email')])]);
        }

        return $user;
    }
}
