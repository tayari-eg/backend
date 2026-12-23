<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Actions\CreateCustomerAction;
use App\Domains\Accounts\Actions\UpdateUserAction;
use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Enums\RegisterAs;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaveUserConflictTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The Actions run without the request rules, as when another request saves the same value after validation.
     *
     * @return array<string, list<string>>
     */
    private function errorsOf(Closure $save): array
    {
        try {
            $save();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('The save was expected to be refused.');
    }

    public function test_creating_an_account_with_a_phone_or_email_just_taken_is_a_validation_error(): void
    {
        $taken = User::factory()->create(['email' => 'taken@example.com']);
        $create = fn (string $phone, string $email): Closure => fn () => app(CreateCustomerAction::class)->handle('Mona', PhoneNumber::from($phone), 'secret-pass', RegisterAs::Business, Locale::En, $email);

        $this->assertSame(['phone' => [__('admin.phone_belongs_to_account')]], $this->errorsOf($create($taken->phone, 'new@example.com')));
        $this->assertSame(['email'], array_keys($this->errorsOf($create('+201055555555', 'taken@example.com'))));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_updating_an_account_to_a_phone_or_email_just_taken_is_a_validation_error(): void
    {
        $taken = User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create(['name' => 'Old']);
        $update = fn (array $attributes): Closure => fn () => app(UpdateUserAction::class)->handle(User::query()->findOrFail($user->id), ['name' => 'New', ...$attributes]);

        $this->assertSame(['phone' => [__('admin.phone_belongs_to_account')]], $this->errorsOf($update(['phone' => $taken->phone])));
        $this->assertSame(['email'], array_keys($this->errorsOf($update(['email' => 'taken@example.com']))));
        $this->assertSame('Old', $user->refresh()->name);
    }
}
