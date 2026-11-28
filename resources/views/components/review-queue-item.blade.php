{{--
    FIX-08: one request card for the dashboard review queues.
    Props: href, reference, title, subtitle, badge, actionLabel.
    Slots: default = role-specific details (venue, equipment, date and time);
           "actions" = role-specific action area (replaces the default link).
--}}
@props(['href', 'reference', 'title', 'subtitle' => null, 'badge' => null, 'actionLabel' => 'Review request'])
<article {{ $attributes->merge(['class' => 'rounded-2xl border border-slate-200 p-4']) }} data-review-queue-item>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0 flex-1">
            <a href="{{ $href }}" class="font-semibold text-slate-900 hover:text-cyan-700">{{ $reference }} — {{ $title }}</a>
            @if($subtitle)
                <p class="mt-1 text-sm text-slate-600">{{ $subtitle }}</p>
            @endif
            @if(trim((string) $slot) !== '')
                <div class="mt-3 text-sm text-slate-700">{{ $slot }}</div>
            @endif
        </div>
        <div class="flex shrink-0 flex-col items-start gap-2 sm:items-end">
            @if($badge)
                <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">{{ $badge }}</span>
            @endif
            @isset($actions)
                {{ $actions }}
            @else
                <a href="{{ $href }}" class="inline-flex items-center justify-center rounded-xl bg-cyan-700 px-4 py-2 text-sm font-semibold text-white transition hover:bg-cyan-800">{{ $actionLabel }}</a>
            @endisset
        </div>
    </div>
</article>
