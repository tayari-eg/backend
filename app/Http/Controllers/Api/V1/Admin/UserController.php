<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Accounts\Actions\BlockUserAction;
use App\Domains\Accounts\Actions\CreateCustomerAction;
use App\Domains\Accounts\Actions\DeleteUserAction;
use App\Domains\Accounts\Actions\UnblockUserAction;
use App\Domains\Accounts\Actions\UpdateUserAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\BlockUserRequest;
use App\Http\Requests\Api\V1\Admin\ListUsersRequest;
use App\Http\Requests\Api\V1\Admin\StoreCustomerRequest;
use App\Http\Requests\Api\V1\Admin\UpdateCustomerRequest;
use App\Http\Resources\Api\V1\Admin\CustomerResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class UserController extends Controller
{
    /**
     * @var list<string>
     */
    private const array LIST_RELATIONS = ['media', 'businessProfile'];

    /**
     * @var list<string>
     */
    public const array DETAIL_RELATIONS = ['media', 'businessProfile.businessType', 'businessProfile.links', 'businessProfile.media'];

    /**
     * Customer and business accounts (never staff), newest first.
     */
    public function index(ListUsersRequest $request): AnonymousResourceCollection
    {
        $users = User::query()
            ->customers()
            ->with(self::LIST_RELATIONS)
            ->whereMatchesSearch($request->searchPhone(), $request->searchPhoneDigits(), $request->searchName())
            ->when($request->validated('account_type'), fn ($query, string $accountType) => $query->where('account_type', $accountType))
            ->when($request->validated('status'), fn ($query, string $status) => $query->where('status', $status))
            ->when($request->phoneVerified() !== null, fn ($query) => $request->phoneVerified()
                ? $query->whereNotNull('phone_verified_at')
                : $query->whereNull('phone_verified_at'))
            ->when($request->filtersNationalIdStatus(), fn ($query) => $query->whereNationalIdStatus($request->nationalIdStatus()))
            ->when($request->validated('business_profile_status'), fn ($query, string $status) => $query
                ->whereHas('businessProfile', fn ($profiles) => $profiles->where('verification_status', $status)))
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return CustomerResource::collection($users);
    }

    /**
     * Show a customer with the national ID and the business profile.
     */
    public function show(User $customer): CustomerResource
    {
        return CustomerResource::make($customer->load(self::DETAIL_RELATIONS));
    }

    /**
     * Create a business or tayar account; the phone counts as verified.
     */
    public function store(StoreCustomerRequest $request, CreateCustomerAction $createCustomer): JsonResponse
    {
        $customer = $createCustomer->handle(
            $request->validated('name'),
            $request->phoneNumber(),
            $request->validated('password'),
            $request->registerAs(),
            $request->userLocale(),
            $request->validated('email'),
        );

        return CustomerResource::make($customer->load(self::DETAIL_RELATIONS))
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Update a customer's name, phone, email or language; send only the fields that change.
     */
    public function update(UpdateCustomerRequest $request, User $customer, UpdateUserAction $updateUser): CustomerResource
    {
        return CustomerResource::make($updateUser->handle($customer, $request->validated())->load(self::DETAIL_RELATIONS));
    }

    /**
     * Delete a customer with no orders and no wallet transactions, with their profiles and documents.
     */
    public function destroy(Request $request, User $customer, DeleteUserAction $deleteUser): Response
    {
        $deleteUser->handle($customer, $request->user());

        return response()->noContent();
    }

    /**
     * Block a customer with a reason; their mobile logins are signed out.
     */
    public function block(BlockUserRequest $request, User $customer, BlockUserAction $blockUser): CustomerResource
    {
        $blockUser->handle($customer, $request->validated('reason'), $request->user());

        return CustomerResource::make($customer->load(self::DETAIL_RELATIONS));
    }

    /**
     * Unblock a customer.
     */
    public function unblock(User $customer, UnblockUserAction $unblockUser): CustomerResource
    {
        return CustomerResource::make($unblockUser->handle($customer)->load(self::DETAIL_RELATIONS));
    }
}
