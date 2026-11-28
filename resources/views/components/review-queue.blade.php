{{--
    FIX-08: one dashboard review-queue layout for every role (Venue Custodian, Equipment
    Custodian, Supply Office Personnel, Supply Office Admin, IGP). Headings, descriptions,
    details and actions stay role-specific; only the structure is shared.
    Props: heading, description, count, countLabel, id. Slot: x-review-queue-item cards
    (or an empty-state message). Named slot "footer" for a "view all" link.
--}}
@props(['heading', 'description' => null, 'count' => 0, 'countLabel' => 'waiting', 'id' => null])
@php $headingId = $id ?? 'review-queue-' . \Illuminate\Support\Str::slug($heading); @endphp
<section {{ $attributes->merge(['class' => 'mb-6 rounded-3xl border border-cyan-200 bg-white p-5 shadow-sm ring-1 ring-cyan-100 sm:p-6']) }} aria-labelledby="{{ $headingId }}" data-review-queue>
    <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h2 id="{{ $headingId }}" class="text-xl font-semibold text-slate-900">{{ $heading }}</h2>
            @if($description)
                <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
            @endif
        </div>
        <span class="shrink-0 rounded-full bg-cyan-100 px-3 py-1 text-xs font-semibold text-cyan-800" data-review-queue-count>{{ $count }} {{ $countLabel }}</span>
    </div>
    <div class="space-y-3">
        {{ $slot }}
    </div>
    @isset($footer)
        <div class="mt-4 text-right">{{ $footer }}</div>
    @endisset
</section>
