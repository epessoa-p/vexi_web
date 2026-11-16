<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\LoginController;
use App\Models\UserNotification;
use App\Support\Alerts;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;

/**
 * Campana de notificaciones (§14.4): lo que requiere atención (en vivo) y las
 * novedades personales (con leído / no leído). Cada quien ve solo lo suyo y
 * solo de la veterinaria activa.
 */
class NotificationController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $onlyUnread = request('filter') === 'unread';

        $notifications = UserNotification::for($user)
            ->when($onlyUnread, fn ($q) => $q->unread())
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('notifications.index', [
            'alerts' => Alerts::for($user, app(Tenancy::class)->company()),
            'notifications' => $notifications,
            'onlyUnread' => $onlyUnread,
            'unread' => UserNotification::for($user)->unread()->count(),
        ]);
    }

    /** Contenido del desplegable y número del globo, para refrescarlo sin recargar. */
    public function panel(): JsonResponse
    {
        $summary = self::summary();

        return response()->json([
            'badge' => $summary['badge'],
            'html' => request()->boolean('count_only') ? null : view('notifications.panel', $summary)->render(),
        ]);
    }

    /** Abre una novedad: la marca como leída y lleva a lo que avisa. */
    public function open(UserNotification $notification)
    {
        abort_unless($notification->user_id === auth()->id(), 404);

        if (! $notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return redirect(LoginController::internalPath($notification->url) ?? route('notifications.index'));
    }

    public function readAll()
    {
        UserNotification::for(auth()->user())->unread()->update(['read_at' => now()]);

        return back()->with('success', 'Todas las novedades quedaron como leídas.');
    }

    /**
     * Lo que muestra la campana. El globo suma novedades sin leer y grupos de
     * pendientes: cada grupo cuenta una vez, aunque tenga 40 vacunas atrasadas.
     *
     * @return array{alerts: array, latest: \Illuminate\Support\Collection, unread: int, badge: int}
     */
    public static function summary(): array
    {
        $user = auth()->user();
        $alerts = Alerts::for($user, app(Tenancy::class)->company());
        $unread = UserNotification::for($user)->unread()->count();

        return [
            'alerts' => $alerts,
            'latest' => UserNotification::for($user)->latest()->limit(8)->get(),
            'unread' => $unread,
            'badge' => $unread + count($alerts),
        ];
    }
}
