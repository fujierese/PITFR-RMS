@extends('layouts.app')

@section('title', 'Reservation History')

{{--
    FIX-03-DEC: one Reservation History page for every role. The controller decides which
    records the role may see ($context['role']: requestor | custodian | supply | igp); this
    view only adds the columns, cards and filters that matter for that role.
--}}
@section('content')
@php
    $role = $context['role'];
    $columns = $context['columns'];
    $show = fn (string $column): bool => in_array($column, $columns, true);
    $viewer = auth()->user();
    $filters = [
        ['type' => 'select', 'name' => 'year', 'label' => 'Year', 'value' => (string) request('year'), 'options' => ['' => 'All years'] + collect($years)->mapWithKeys(fn ($y) => [$y => $y])->all()],
        ['type' => 'select', 'name' => 'venue', 'label' => 'Facility', 'value' => (string) request('venue'), 'options' => ['' => 'All facilities'] + collect($venues)->mapWithKeys(fn ($v) => [$v => $v])->all()],
    ];
    if ($role === 'supply') {
        $filters[] = ['type' => 'select', 'name' => 'category', 'label' => 'Requester', 'value' => (string) request('category'), 'options' => ['' => 'All requesters', 'internal' => 'PIT (internal)', 'outsider' => 'Outsider (IGP)']];
    }
    if ($show('equipment')) {
        $filters[] = ['type' => 'select', 'name' => 'equipment_status', 'label' => 'Equipment', 'value' => (string) request('equipment_status'), 'options' => ['' => 'All reservations', 'with_equipment' => 'With borrowed equipment', 'issues' => 'Damaged or missing recorded']];
    }
    $filters[] = ['type' => 'select', 'name' => 'sort', 'label' => 'Sort', 'value' => request('sort', 'newest'), 'default' => 'newest', 'options' => ['newest' => 'Newest first', 'oldest' => 'Oldest first']];
    $toneClasses = [
        'emerald' => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        'amber' => 'bg-amber-50 text-amber-900 ring-amber-200',
        'rose' => 'bg-rose-50 text-rose-800 ring-rose-200',
        'sky' => 'bg-sky-50 text-sky-800 ring-sky-200',
        'slate' => 'bg-slate-100 text-slate-700 ring-slate-200',
    ];
    $rows = collect($reservations->items())->map(function ($reservation) use ($viewer, $context) {
        $equipment = \App\Support\RequestStatusSummary::equipment($reservation);
        $assignment = collect();
        if ($context['role'] === 'custodian') {
            $reservationVenues = collect($reservation->getVenueNames())->map(fn ($v) => mb_strtolower($v));
            $reservationEquipment = collect(array_keys($reservation->getAdditionalEquipmentQuantities()))->map(fn ($e) => mb_strtolower($e));
            $assignment = $context['venueNames']->filter(fn ($v) => $reservationVenues->contains(mb_strtolower($v)))
                ->concat($context['equipmentNames']->filter(fn ($e) => $reservationEquipment->contains(mb_strtolower($e))))
                ->values();
        }

        return [
            'model' => $reservation,
            'equipment' => $equipment,
            'assignment' => $assignment,
            'outsider' => $reservation->requester?->requestor_type === 'outsider',
            'requesterLine' => $reservation->organization_name ?: ($reservation->department ?: $reservation->requester?->office_or_organization),
            'canView' => $viewer->can('view', $reservation),
        ];
    });
@endphp
<main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6" data-history-role="{{ $role }}">
    <header class="rounded-3xl bg-slate-900 p-6 text-white shadow-lg">
        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-emerald-300">Records</p>
        <h1 class="mt-2 text-3xl font-bold">Reservation History</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-300" data-history-description>{{ $context['description'] }}</p>
    </header>

    @if($loadError)
        <section class="rounded-3xl border border-rose-200 bg-rose-50 p-8 text-center" role="alert" data-history-error>
            <p class="text-lg font-semibold text-rose-900">Reservation history could not be loaded.</p>
            <p class="mt-1 text-sm text-rose-800">Please try again. If the problem continues, contact the PIT Supply Office.</p>
            <a href="{{ request()->fullUrl() }}" class="mt-4 inline-flex rounded-xl bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-800">Try again</a>
        </section>
    @else
        @if($hasAnyHistory && $summary !== [])
            <section class="grid grid-cols-2 gap-3 {{ count($summary) >= 4 ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }}" aria-label="History summary" data-history-summary>
                @foreach($summary as $card)
                    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $card['label'] }}</p>
                        <p class="mt-1 text-2xl font-bold text-slate-900">{{ number_format($card['value']) }}</p>
                    </div>
                @endforeach
            </section>
        @endif

        <x-search-filter-bar
            :action="route('history.index')"
            :search="(string) request('search')"
            placeholder="Search by reference number or activity name"
            :filters="$filters"
        />

        <section class="relative overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm" aria-labelledby="history-results-title" data-history-results>
            {{-- Loading state while a search or filter is applied. --}}
            <div class="absolute inset-0 z-10 hidden items-center justify-center bg-white/80" data-history-loading role="status" aria-live="polite">
                <span class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                    <svg class="h-5 w-5 animate-spin text-emerald-600" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                    Loading reservation history…
                </span>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-3">
                <h2 id="history-results-title" class="text-sm font-semibold text-slate-900">Completed reservations</h2>
                @if($hasAnyHistory)
                    <p class="text-sm text-slate-500" aria-live="polite">{{ $reservations->total() }} {{ \Illuminate\Support\Str::plural('reservation', $reservations->total()) }}{{ $filtersActive ? ' match' : '' }}</p>
                @endif
            </div>

            @if(! $hasAnyHistory)
                <div class="px-6 py-14 text-center" data-history-empty="none">
                    <p class="text-base font-semibold text-slate-900">No reservation history yet</p>
                    <p class="mx-auto mt-1 max-w-xl text-sm text-slate-500">{{ $context['empty'] }}</p>
                </div>
            @elseif($rows->isEmpty())
                <div class="px-6 py-14 text-center" data-history-empty="filtered">
                    <p class="text-base font-semibold text-slate-900">No reservations match your search or filters</p>
                    <p class="mt-1 text-sm text-slate-500">{{ request()->filled('search') ? 'Nothing matches “' . request('search') . '”. ' : '' }}Try other words or clear the filters.</p>
                    <a href="{{ route('history.index') }}" class="mt-4 inline-flex rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100">Clear search and filters</a>
                </div>
            @else
                {{-- Desktop: table --}}
                <div class="hidden overflow-x-auto lg:block">
                    <table class="min-w-full text-left text-sm" data-history-table>
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-semibold">Reference</th>
                                <th scope="col" class="px-4 py-3 font-semibold">Activity</th>
                                @if($show('requester'))<th scope="col" class="px-4 py-3 font-semibold">{{ $role === 'igp' ? 'Client' : 'Requester' }}</th>@endif
                                @if($show('category'))<th scope="col" class="px-4 py-3 font-semibold">Category</th>@endif
                                <th scope="col" class="px-4 py-3 font-semibold">Facility</th>
                                <th scope="col" class="px-4 py-3 font-semibold">Date and time</th>
                                @if($show('assignment'))<th scope="col" class="px-4 py-3 font-semibold">Your assignment</th>@endif
                                <th scope="col" class="px-4 py-3 font-semibold">Status</th>
                                <th scope="col" class="px-4 py-3 font-semibold"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach($rows as $row)
                                @php $reservation = $row['model']; @endphp
                                <tr class="align-top hover:bg-slate-50/70" data-history-row="{{ $reservation->control_number }}">
                                    <td class="px-4 py-3 font-semibold text-slate-900 whitespace-nowrap">{{ $reservation->control_number }}</td>
                                    <td class="px-4 py-3 text-slate-800">{{ $reservation->name_of_activity }}</td>
                                    @if($show('requester'))
                                        <td class="px-4 py-3 text-slate-700">{{ $reservation->requester?->name ?? '—' }}@if($row['requesterLine'])<span class="block text-xs text-slate-500">{{ $row['requesterLine'] }}</span>@endif</td>
                                    @endif
                                    @if($show('category'))
                                        <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $row['outsider'] ? $toneClasses['sky'] : $toneClasses['slate'] }}">{{ $row['outsider'] ? 'Outsider' : 'PIT' }}</span></td>
                                    @endif
                                    <td class="px-4 py-3 text-slate-700">{{ implode(', ', $reservation->getVenueNames()) }}</td>
                                    <td class="px-4 py-3 text-slate-700">@foreach($reservation->getVenueScheduleSummaries() as $schedule)<span class="block">{{ $schedule['label'] }}</span>@endforeach</td>
                                    @if($show('assignment'))
                                        <td class="px-4 py-3 text-slate-700">{{ $row['assignment']->implode(', ') ?: '—' }}</td>
                                    @endif
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $toneClasses['emerald'] }}"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>Completed</span>
                                        @if($show('equipment') && $row['equipment']['applicable'])
                                            <span class="mt-1 block w-fit rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $toneClasses[$row['equipment']['tone']] ?? $toneClasses['slate'] }}">Equipment: {{ $row['equipment']['label'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        @if($row['canView'])
                                            <a class="inline-flex items-center gap-1 rounded-lg border border-emerald-200 px-3 py-1.5 text-sm font-semibold text-emerald-800 hover:border-emerald-400 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500" href="{{ \App\Support\BackNavigation::detailsUrl($reservation->id) }}">View details <span aria-hidden="true">→</span></a>
                                        @else
                                            <span class="text-xs text-slate-400">Details restricted</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Mobile and tablet: cards --}}
                <div class="divide-y divide-slate-100 lg:hidden">
                    @foreach($rows as $row)
                        @php $reservation = $row['model']; @endphp
                        <article class="space-y-3 p-4 sm:p-5">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Reference</p>
                                    <p class="mt-0.5 font-semibold text-slate-900">{{ $reservation->control_number }}</p>
                                </div>
                                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $toneClasses['emerald'] }}"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>Completed</span>
                            </div>
                            <p class="text-base font-semibold text-slate-900">{{ $reservation->name_of_activity }}</p>
                            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                @if($show('requester'))
                                    <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $role === 'igp' ? 'Client' : 'Requester' }}</dt><dd class="mt-1 text-slate-700">{{ $reservation->requester?->name ?? '—' }}{{ $row['requesterLine'] ? ' · ' . $row['requesterLine'] : '' }}@if($show('category')) <span class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $row['outsider'] ? $toneClasses['sky'] : $toneClasses['slate'] }}">{{ $row['outsider'] ? 'Outsider' : 'PIT' }}</span>@endif</dd></div>
                                @endif
                                <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Facility</dt><dd class="mt-1 text-slate-700">{{ implode(', ', $reservation->getVenueNames()) }}</dd></div>
                                <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Date and time</dt><dd class="mt-1 space-y-1 text-slate-700">@foreach($reservation->getVenueScheduleSummaries() as $schedule)<span class="block">{{ $schedule['label'] }}</span>@endforeach</dd></div>
                                @if($show('assignment'))
                                    <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Your assignment</dt><dd class="mt-1 text-slate-700">{{ $row['assignment']->implode(', ') ?: '—' }}</dd></div>
                                @endif
                                @if($show('equipment') && $row['equipment']['applicable'])
                                    <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Equipment</dt><dd class="mt-1"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $toneClasses[$row['equipment']['tone']] ?? $toneClasses['slate'] }}">{{ $row['equipment']['label'] }}</span></dd></div>
                                @endif
                            </dl>
                            <div>
                                @if($row['canView'])
                                    <a class="inline-flex w-full items-center justify-center gap-1 rounded-lg border border-emerald-200 px-3 py-2 text-sm font-semibold text-emerald-800 hover:border-emerald-400 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 sm:w-auto" href="{{ \App\Support\BackNavigation::detailsUrl($reservation->id) }}">View details <span aria-hidden="true">→</span></a>
                                @else
                                    <span class="text-xs text-slate-400">Details restricted</span>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>

                @if($reservations->hasPages())
                    <div class="border-t border-slate-100 p-4">{{ $reservations->links() }}</div>
                @endif
            @endif
        </section>
    @endif
</main>
<script>
    (function () {
        var loading = document.querySelector('[data-history-loading]');
        var form = document.querySelector('[data-search-filter-bar]');
        if (!loading || !form) return;
        var show = function () { loading.classList.remove('hidden'); loading.classList.add('flex'); };
        form.addEventListener('submit', show);
        document.querySelectorAll('[data-sfb-clear], [data-history-results] nav a').forEach(function (link) { link.addEventListener('click', show); });
        // Hide again if the page is restored from the back/forward cache.
        window.addEventListener('pageshow', function () { loading.classList.add('hidden'); loading.classList.remove('flex'); });
    })();
</script>
@endsection
