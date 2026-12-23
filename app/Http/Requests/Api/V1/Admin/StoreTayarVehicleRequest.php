<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Tayars\Enums\TayarDocument;
use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Requests\Api\V1\Client\StoreTayarProfileRequest as ClientStoreTayarProfileRequest;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class StoreTayarVehicleRequest extends ClientStoreTayarProfileRequest
{
    public function authorize(): Response
    {
        return Response::allow();
    }

    /**
     * The vehicle fields of the application form.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), ['national_id_number', ...array_column(TayarDocument::cases(), 'value')]);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var TayarProfile $profile */
            $profile = $this->route('tayarProfile');

            if ($profile->vehicles()->exists()) {
                $validator->errors()->add('vehicle', __('admin.tayar_has_vehicle'));
            }

            if ($this->vehicleTypeRequiresLicense($this->input('vehicle_type_id')) && ! $profile->hasMedia(TayarDocument::DrivingLicense->value)) {
                $validator->errors()->add(TayarDocument::DrivingLicense->value, __('validation.required', ['attribute' => __('validation.attributes.driving_license')]));
            }
        }];
    }
}
