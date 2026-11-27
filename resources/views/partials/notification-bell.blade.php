@php($notificationCenter = app(\App\Notifications\NotificationCenter::class)->summary(auth()->user()))
<details class="group relative">
    <summary aria-label="Open notifications{{ $notificationCenter['unread_count'] ? ', '.$notificationCenter['unread_count'].' unread' : '' }}" class="relative grid size-10 cursor-pointer list-none place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:border-court-300 hover:bg-court-50 hover:text-court-800 [&::-webkit-details-marker]:hidden">
        <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" /></svg>
        @if ($notificationCenter['unread_count'])<span class="absolute -right-1 -top-1 grid min-w-5 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white">{{ min(99, $notificationCenter['unread_count']) }}@if($notificationCenter['unread_count'] > 99)+@endif</span>@endif
    </summary>
    <div class="absolute right-0 top-[calc(100%+0.6rem)] z-50 w-[min(23rem,calc(100vw-2rem))] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl shadow-slate-900/15">
        <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
            <div><p class="text-sm font-semibold text-slate-950">Notifications</p><p class="text-xs text-slate-500">{{ $notificationCenter['unread_count'] ? $notificationCenter['unread_count'].' unread' : 'You are all caught up' }}</p></div>
            @if ($notificationCenter['unread_count'])<form method="post" action="{{ route('notifications.read-all') }}">@csrf @method('PATCH')<button class="text-xs font-semibold text-court-700 hover:text-court-900">Mark all read</button></form>@endif
        </div>
        <div class="max-h-[min(28rem,calc(100dvh-10rem))] divide-y divide-slate-100 overflow-y-auto">
            @forelse ($notificationCenter['notifications'] as $notification)
                <a href="{{ $notification['open_url'] }}" class="block px-4 py-3 transition hover:bg-court-50 {{ $notification['read_at'] ? '' : 'bg-court-50/60' }}">
                    <div class="flex gap-3"><span class="mt-1 size-2 shrink-0 rounded-full {{ $notification['read_at'] ? 'bg-slate-200' : 'bg-court-500' }}"></span><div class="min-w-0"><p class="text-[10px] font-bold uppercase tracking-[0.12em] text-court-700">{{ str($notification['category'])->replace('_', ' ')->title() }}</p><p class="mt-0.5 text-sm font-semibold text-slate-900">{{ $notification['title'] }}</p><p class="mt-1 line-clamp-2 text-xs leading-5 text-slate-600">{{ $notification['message'] }}</p><time class="mt-1 block text-[11px] text-slate-400" datetime="{{ $notification['created_at'] }}">{{ $notification['created_human'] }}</time></div></div>
                </a>
            @empty
                <div class="px-5 py-10 text-center"><p class="text-sm font-semibold text-slate-800">No notifications yet</p><p class="mt-1 text-xs leading-5 text-slate-500">Booking, payment, and game-day updates will appear here.</p></div>
            @endforelse
        </div>
        <a href="{{ route('notifications.index') }}" class="block border-t border-slate-100 px-4 py-3 text-center text-sm font-semibold text-court-800 hover:bg-court-50">View all notifications</a>
    </div>
</details>
