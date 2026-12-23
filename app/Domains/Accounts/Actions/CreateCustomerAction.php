<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Enums\RegisterAs;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateCustomerAction
{
    /**
     * Staff create a business or tayar account. The phone counts as verified: staff vouch for it, and login needs a
     * verified phone.
     *
     * @throws ValidationException when another account took the phone or the email after validation
     */
    public function handle(string $name, PhoneNumber $phone, #[\SensitiveParameter] string $password, RegisterAs $registerAs, Locale $locale, ?string $email): User
    {
        $user = new User([
            'name' => $name,
            'phone' => $phone->value,
            'email' => $email,
            'password' => $password,
            'account_type' => $registerAs->accountType(),
            'locale' => $locale,
        ]);
        $user->forceFill(['register_as' => $registerAs, 'phone_verified_at' => now()]);

        try {
            // A savepoint when nested, so a failed insert doesn't abort an outer PostgreSQL transaction.
            DB::transaction(fn (): bool => $user->save());
        } catch (UniqueConstraintViolationException) {
            // The request rule passed before another account saved the same phone or email.
            throw ValidationException::withMessages(User::query()->where('phone', $phone->value)->exists()
                ? ['phone' => __('admin.phone_belongs_to_account')]
                : ['email' => __('validation.unique', ['attribute' => __('validation.attributes.email')])]);
        }

        return $user;
    }
}
