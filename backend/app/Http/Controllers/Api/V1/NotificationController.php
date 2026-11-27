<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppNotificationResource;
use App\Models\AppNotification;
use App\Services\ReminderDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        app(ReminderDelivery::class)->deliverDueFor($user->id);
        $limit = max(1, min((int) $request->query('limit', 40), 100));

        $query = AppNotification::query()
            ->with('actor')
            ->where('user_id', $user->id)
            ->latest();

        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        return response()->json([
            'notifications' => AppNotificationResource::collection($query->limit($limit)->get()),
            'unread_count' => $this->countUnread($user->id),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        // The bell polls this, so a due reminder shows up without waiting for the scheduler.
        app(ReminderDelivery::class)->deliverDueFor($request->user()->id);

        return response()->json([
            'unread_count' => $this->countUnread($request->user()->id),
        ]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = AppNotification::query()
            ->with('actor')
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        if (! $notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json([
            'notification' => new AppNotificationResource($notification->fresh('actor')),
            'unread_count' => $this->countUnread($request->user()->id),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        AppNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'unread_count' => 0,
        ]);
    }

    private function countUnread(int $userId): int
    {
        return AppNotification::query()
            ->where('user_id', $userId)
            ->whereNull('read_at')
            ->count();
    }
}
