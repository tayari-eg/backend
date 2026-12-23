<?php

namespace Tests\Feature\Domains\Accounts;

use App\Domains\Accounts\Enums\StaffRole;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Domains\Accounts\Models\BusinessType;
use App\Domains\Tayars\Models\TayarProfile;
use App\Domains\Tayars\Models\Vehicle;
use App\Domains\Tayars\Models\VehicleType;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Tests\TestCase;

class UploadDuringDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Sanctum::actingAs($this->createStaffUser(StaffRole::Admin));
    }

    /**
     * When the parent row goes away: while Media Library still attaches the file, before the copy ends with the media rows
     * already deleted too, or just before the Action locks it.
     *
     * @return array<string, array{class-string, 1?: bool}>
     */
    public static function moments(): array
    {
        return [
            'while the file is attached' => [MediaHasBeenAddedEvent::class],
            'before the copy ends' => [MediaHasBeenAddedEvent::class, true],
            'before the lock' => [TransactionBeginning::class],
        ];
    }

    /**
     * @param  class-string  $moment
     */
    private function deleteDuringUpload(string $moment, bool $withMediaRows, string $table, ?int $id = null): void
    {
        Event::listen($moment, function () use ($withMediaRows, $table, $id): void {
            DB::table($table)->when($id !== null, fn ($query) => $query->where('id', $id))->delete();

            if ($withMediaRows) {
                DB::table('media')->delete();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $files
     */
    private function assertUploadLeavesNothing(string $url, array $files): void
    {
        $this->postJson($url, $files)->assertNotFound()->assertJsonPath('message', __('api.not_found'));

        $this->assertDatabaseCount('media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_a_business_document_uploaded_while_the_profile_is_deleted_is_removed(string $moment, bool $withMediaRows = false): void
    {
        $profile = BusinessProfile::factory()->create();
        $this->deleteDuringUpload($moment, $withMediaRows, 'business_profiles', $profile->id);

        $this->assertUploadLeavesNothing(route('api.v1.admin.business-profiles.documents.store', [$profile, 'tax_card']), ['file' => UploadedFile::fake()->image('card.jpg')]);
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_a_tayar_document_uploaded_while_the_application_is_deleted_is_removed(string $moment, bool $withMediaRows = false): void
    {
        $profile = TayarProfile::factory()->create();
        $this->deleteDuringUpload($moment, $withMediaRows, 'tayar_profiles', $profile->id);

        $this->assertUploadLeavesNothing(route('api.v1.admin.tayar-applications.documents.store', [$profile, 'personal_photo']), ['file' => UploadedFile::fake()->image('me.jpg')]);
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_vehicle_photos_uploaded_while_the_vehicle_is_deleted_are_removed(string $moment, bool $withMediaRows = false): void
    {
        $profile = TayarProfile::factory()->has(Vehicle::factory())->create();
        $this->deleteDuringUpload($moment, $withMediaRows, 'vehicles', $profile->vehicle->id);

        $this->assertUploadLeavesNothing(route('api.v1.admin.tayar-applications.vehicle.documents.store', [$profile, 'vehicle_photos']), [
            'files' => [UploadedFile::fake()->image('one.jpg'), UploadedFile::fake()->image('two.jpg')],
        ]);
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_a_national_id_uploaded_while_the_account_is_deleted_is_removed(string $moment, bool $withMediaRows = false): void
    {
        $customer = User::factory()->create();
        $this->deleteDuringUpload($moment, $withMediaRows, 'users', $customer->id);

        $this->assertUploadLeavesNothing(route('api.v1.admin.users.national-id.store', $customer), [
            'national_id_front' => UploadedFile::fake()->image('front.jpg'),
            'national_id_back' => UploadedFile::fake()->image('back.jpg'),
        ]);
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_a_new_business_profile_deleted_during_its_uploads_leaves_nothing(string $moment, bool $withMediaRows = false): void
    {
        $customer = User::factory()->business()->create();
        $payload = [
            'business_type_id' => BusinessType::factory()->create()->id,
            'business_name' => 'Nile Pharmacy',
            'national_id_front' => UploadedFile::fake()->image('front.jpg'),
            'national_id_back' => UploadedFile::fake()->image('back.jpg'),
        ];
        $this->deleteDuringUpload($moment, $withMediaRows, 'business_profiles');

        $this->assertUploadLeavesNothing(route('api.v1.admin.users.business-profile.store', $customer), $payload);
        $this->assertDatabaseCount('business_profiles', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function vehiclePayload(): array
    {
        return [
            'vehicle_type_id' => VehicleType::factory()->create(['requires_license' => true])->id,
            'plate_number' => 'ABC 123',
            'vehicle_license' => UploadedFile::fake()->image('licence.jpg'),
            'vehicle_photos' => [UploadedFile::fake()->image('one.jpg'), UploadedFile::fake()->image('two.jpg')],
        ];
    }

    /**
     * @return array<string, array{class-string, bool, string}>
     */
    public static function applicationMoments(): array
    {
        $cases = [];

        foreach (['tayar_profiles', 'vehicles'] as $table) {
            foreach (self::moments() as $name => $moment) {
                $cases["{$table} {$name}"] = [$moment[0], $moment[1] ?? false, $table];
            }
        }

        return $cases;
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('applicationMoments')]
    public function test_a_new_tayar_application_deleted_during_its_uploads_leaves_nothing(string $moment, bool $withMediaRows, string $table): void
    {
        $customer = User::factory()->create();
        $payload = [
            ...$this->vehiclePayload(),
            'national_id_number' => '29001011234567',
            ...collect(['national_id_front', 'national_id_back', 'criminal_record', 'personal_photo', 'driving_license'])
                ->mapWithKeys(fn (string $document): array => [$document => UploadedFile::fake()->image("{$document}.jpg")])
                ->all(),
        ];
        $this->deleteDuringUpload($moment, $withMediaRows, $table);

        $this->assertUploadLeavesNothing(route('api.v1.admin.users.tayar-profile.store', $customer), $payload);
        $this->assertDatabaseCount('tayar_profiles', 0);
        $this->assertDatabaseCount('vehicles', 0);
    }

    /**
     * @param  class-string  $moment
     */
    #[DataProvider('moments')]
    public function test_a_new_vehicle_deleted_during_its_uploads_leaves_only_the_application(string $moment, bool $withMediaRows = false): void
    {
        $profile = TayarProfile::factory()->create();
        $licence = $profile->addMedia(UploadedFile::fake()->image('driving.jpg'))->toMediaCollection('driving_license');
        $payload = $this->vehiclePayload();
        Event::listen($moment, function () use ($withMediaRows, $licence): void {
            DB::table('vehicles')->delete();

            if ($withMediaRows) {
                DB::table('media')->where('id', '!=', $licence->id)->delete();
            }
        });

        $this->postJson(route('api.v1.admin.tayar-applications.vehicle.store', $profile), $payload)->assertNotFound();

        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseCount('media', 1);
        $this->assertSame([$licence->getPathRelativeToRoot()], Storage::disk('local')->allFiles());
        $this->assertModelExists($profile);
    }

    public function test_the_admin_uploads_refuse_a_wrong_file_type(): void
    {
        $business = BusinessProfile::factory()->create();
        $tayar = TayarProfile::factory()->has(Vehicle::factory())->create();
        $text = fn (): UploadedFile => UploadedFile::fake()->create('notes.txt', 5, 'text/plain');
        $pdf = fn (): UploadedFile => UploadedFile::fake()->create('photo.pdf', 5, 'application/pdf');

        foreach ([
            [route('api.v1.admin.business-profiles.documents.store', [$business, 'tax_card']), ['file' => $text()], ['file']],
            [route('api.v1.admin.tayar-applications.documents.store', [$tayar, 'criminal_record']), ['file' => $text()], ['file']],
            [route('api.v1.admin.tayar-applications.documents.store', [$tayar, 'personal_photo']), ['file' => $pdf()], ['file']],
            [route('api.v1.admin.tayar-applications.vehicle.documents.store', [$tayar, 'vehicle_license']), ['file' => $text()], ['file']],
            [route('api.v1.admin.tayar-applications.vehicle.documents.store', [$tayar, 'vehicle_photos']), ['files' => [$pdf()]], ['files.0']],
            [route('api.v1.admin.users.national-id.store', $business->user_id), ['national_id_front' => $text(), 'national_id_back' => $text()], ['national_id_front', 'national_id_back']],
        ] as [$url, $files, $errors]) {
            $this->postJson($url, $files)->assertUnprocessable()->assertJsonValidationErrors($errors);
        }

        $this->assertDatabaseCount('media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
