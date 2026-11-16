<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Support\Alerts;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Campana en la app: las mismas novedades y pendientes que en la web. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = UserNotification::for($request->user())
            ->when($request->boolean('unread'), fn ($q) => $q->unread())
            ->latest()
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($n) => ApiPresenter::notification($n)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'unread' => UserNotification::for($request->user())->unread()->count(),
            'alerts' => array_map([ApiPresenter::class, 'alert'], Alerts::for($request->user(), $request->attributes->get('tenant_company'))),
        ]);
    }

    public function read(Request $request, UserNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);

        $notification->read_at ??= now();
        $notification->save();

        return response()->json(ApiPresenter::notification($notification));
    }

    public function readAll(Request $request): JsonResponse
    {
        $count = UserNotification::for($request->user())->unread()->update(['read_at' => now()]);

        return response()->json(['marked' => $count]);
    }
}
