<?php

namespace App\Http\Controllers;

use App\Notifications\NotificationCenter;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class NotificationCenterController extends Controller
{
    public function index(Request $request, NotificationCenter $center): View
    {
        return view('account.notifications.index', [
            'notifications' => $center->paginate($request->user()),
            'unreadCount' => $request->user()->unreadNotifications()->count(),
            'historyUrl' => route('notifications.index'),
            ...$this->seo(),
        ]);
    }

    public function ownerIndex(Request $request, NotificationCenter $center, TenantContext $context): Response
    {
        Gate::authorize('viewDashboard', $context->organization());

        return Inertia::render('Owner/Notifications/Index', [
            'notifications' => $center->paginate($request->user()),
            'unreadCount' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    public function summary(Request $request, NotificationCenter $center): JsonResponse
    {
        return response()->json($center->summary($request->user()))
            ->header('Cache-Control', 'no-store, private');
    }

    public function open(Request $request, string $notification, NotificationCenter $center): RedirectResponse
    {
        $item = $this->notification($request, $notification);
        $item->markAsRead();

        return redirect()->to($center->destination($item));
    }

    public function read(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $item = $this->notification($request, $notification);
        $item->markAsRead();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => $request->user()->unreadNotifications()->count()]);
        }

        return back()->with('status', 'Notification marked as read.');
    }

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now('UTC')]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'unread_count' => 0]);
        }

        return back()->with('status', 'All notifications marked as read.');
    }

    private function notification(Request $request, string $id): DatabaseNotification
    {
        return $request->user()->notifications()->whereKey($id)->firstOrFail();
    }

    /** @return array{seo: array<string, string>, structuredData: array<never>} */
    private function seo(): array
    {
        return ['seo' => [
            'title' => 'Notifications',
            'description' => 'Your private FinACourt booking, payment, and venue updates.',
            'canonical' => route('notifications.index'),
            'robots' => 'noindex,nofollow',
            'type' => 'website',
        ], 'structuredData' => []];
    }
}
