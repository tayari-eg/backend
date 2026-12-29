<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Domains\Accounts\Actions\DeleteUserNotificationAction;
use App\Domains\Accounts\Actions\MarkAllNotificationsReadAction;
use App\Domains\Accounts\Actions\MarkNotificationReadAction;
use App\Domains\Accounts\Actions\MarkNotificationUnreadAction;
use App\Domains\Accounts\Models\UserNotification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Client\ListNotificationsRequest;
use App\Http\Resources\Api\V1\Client\NotificationResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class NotificationController extends Controller
{
    /**
     * My notifications of both modes, newest first, with cursor pages.
     */
    public function index(ListNotificationsRequest $request): AnonymousResourceCollection
    {
        $notifications = $request->user()->inboxNotifications()
            ->when($request->boolean('unread'), fn ($query) => $query->unread())
            ->with('staffNotification')
            ->orderByDesc('id')
            ->cursorPaginate($request->perPage());

        return NotificationResource::collection($notifications);
    }

    /**
     * How many of my notifications are unread.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return $this->unreadCountResponse($request->user());
    }

    /**
     * One of my notifications. Opening it does not mark it as read.
     */
    public function show(UserNotification $notification): NotificationResource
    {
        Gate::authorize('view', $notification);

        return NotificationResource::make($notification->load('staffNotification'));
    }

    /**
     * Mark one of my notifications as read. Marking it again changes nothing.
     */
    public function markRead(UserNotification $notification, MarkNotificationReadAction $markRead): NotificationResource
    {
        Gate::authorize('update', $notification);

        return NotificationResource::make($markRead->handle($notification)->load('staffNotification'));
    }

    /**
     * Mark one of my notifications as unread. Marking it again changes nothing.
     */
    public function markUnread(UserNotification $notification, MarkNotificationUnreadAction $markUnread): NotificationResource
    {
        Gate::authorize('update', $notification);

        return NotificationResource::make($markUnread->handle($notification)->load('staffNotification'));
    }

    /**
     * Mark all my notifications as read, and return the new unread count.
     */
    public function markAllRead(Request $request, MarkAllNotificationsReadAction $markAllRead): JsonResponse
    {
        $markAllRead->handle($request->user());

        return $this->unreadCountResponse($request->user());
    }

    /**
     * Delete one of my notifications from my inbox.
     */
    public function destroy(UserNotification $notification, DeleteUserNotificationAction $deleteNotification): Response
    {
        Gate::authorize('delete', $notification);

        $deleteNotification->handle($notification);

        return response()->noContent();
    }

    private function unreadCountResponse(User $user): JsonResponse
    {
        return response()->json(['data' => ['unread_count' => $user->inboxNotifications()->unread()->count()]]);
    }
}
