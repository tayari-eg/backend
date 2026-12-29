<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Accounts\Actions\CreateStaffNotificationAction;
use App\Domains\Accounts\Actions\DeleteStaffNotificationAction;
use App\Domains\Accounts\Actions\UpdateStaffNotificationAction;
use App\Domains\Accounts\Models\StaffNotification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ListStaffNotificationsRequest;
use App\Http\Requests\Api\V1\Admin\StoreStaffNotificationRequest;
use App\Http\Requests\Api\V1\Admin\UpdateStaffNotificationRequest;
use App\Http\Resources\Api\V1\Admin\StaffNotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class NotificationController extends Controller
{
    /**
     * @var list<string>
     */
    private const array RELATIONS = ['creator', 'user'];

    /**
     * Every notification staff sent, newest first.
     */
    public function index(ListStaffNotificationsRequest $request): AnonymousResourceCollection
    {
        $notifications = StaffNotification::query()
            ->with(self::RELATIONS)
            ->when($request->audience(), fn ($query, $audience) => $query->where('audience', $audience))
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return StaffNotificationResource::collection($notifications);
    }

    /**
     * Show one sent notification with its text in every language.
     */
    public function show(StaffNotification $staffNotification): StaffNotificationResource
    {
        return StaffNotificationResource::make($staffNotification->load(self::RELATIONS));
    }

    /**
     * Send a notification to one user or a group, in the inbox and as a push. Sending the same idempotency_key again
     * returns the notification already created (200) instead of a second one (201).
     */
    public function store(StoreStaffNotificationRequest $request, CreateStaffNotificationAction $createNotification): JsonResponse
    {
        $notification = $createNotification->handle(
            $request->user(),
            $request->idempotencyKey(),
            $request->audience(),
            $request->recipientId(),
            $request->validated('title'),
            $request->validated('body'),
        );

        return StaffNotificationResource::make($notification->load(self::RELATIONS))
            ->response()
            ->setStatusCode($notification->wasRecentlyCreated ? HttpStatus::HTTP_CREATED : HttpStatus::HTTP_OK);
    }

    /**
     * Change the text in every recipient's inbox; send only the fields that change. Nothing is pushed again.
     */
    public function update(UpdateStaffNotificationRequest $request, StaffNotification $staffNotification, UpdateStaffNotificationAction $updateNotification): StaffNotificationResource
    {
        return StaffNotificationResource::make($updateNotification->handle($staffNotification, $request->validated())->load(self::RELATIONS));
    }

    /**
     * Delete a notification from every recipient's inbox. Pushes already on phones stay there.
     */
    public function destroy(StaffNotification $staffNotification, DeleteStaffNotificationAction $deleteNotification): Response
    {
        $deleteNotification->handle($staffNotification);

        return response()->noContent();
    }
}
