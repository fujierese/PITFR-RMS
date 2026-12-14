@extends('layouts.app')
@section('title', $pageTitle ?? 'For Rescheduling')

@section('content')
<div class="space-y-6">
    <x-page-header eyebrow="Reservation Management" :title="$pageTitle ?? 'For Rescheduling'" :description="$pageDescription ?? 'Requests that need a new date or time.'" accent="amber">
        <x-slot:actions><a href="{{ route('supply-office.index') }}" class="inline-flex items-center justify-center rounded-full border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-100">Back to Dashboard</a></x-slot:actions>
    </x-page-header>

    <div class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-slate-200/50">
        @include('supply-office.partials.request-filters', ['action' => route($listRoute ?? 'supply-office.requests.needs-reschedule')])

        <div class="overflow-x-auto">
            <table class="min-w-[1050px] w-full text-left text-sm text-slate-600">
                <thead class="border-b border-slate-200 text-slate-500">
                    <tr>
                        <th class="px-4 py-3 font-medium">Control Number</th>
                        <th class="px-4 py-3 font-medium">Activity</th>
                        <th class="px-4 py-3 font-medium">Facility</th>
                        <th class="px-4 py-3 font-medium">Equipment</th>
                        <th class="px-4 py-3 font-medium">Facility Schedules</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3 font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($requests as $request)
                        <tr class="cursor-pointer transition hover:bg-slate-50 focus:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-amber-500" data-request-url="{{ \App\Support\BackNavigation::detailsUrl($request->id) }}" role="link" tabindex="0" aria-label="Open request details for {{ $request->control_number }}">
                            <td class="px-4 py-4 font-medium text-slate-900">{{ $request->control_number }}</td>
                            <td class="px-4 py-4">
                                <p class="font-medium text-slate-900">{{ $request->name_of_activity ?? '—' }}</p>
                                <p class="mt-1 text-xs text-slate-500">{{ $request->requester?->name ?? 'Unknown' }}@if($request->department) <span aria-hidden="true">·</span> {{ $request->department }}@endif</p>
                            </td>
                            <td class="px-4 py-4">{{ implode(', ', $request->getVenueNames()) ?: '—' }}</td>
                            <td class="px-4 py-4">{{ implode(', ', $request->getVenueEquipmentLabels() ?: $request->getEquipmentItems()) ?: '—' }}</td>
                            <td class="px-4 py-4 whitespace-nowrap">
                                @foreach($request->getVenueScheduleSummaries() as $schedule)
                                    <p class="mb-2 last:mb-0"><span class="font-medium">{{ $schedule['venue'] }}</span><span class="mt-1 block text-xs text-slate-500">{{ $schedule['label'] }}</span></p>
                                @endforeach
                            </td>
                            <td class="px-4 py-4"><x-request-status-badge :request="$request" /></td>
                            <td class="px-4 py-4 whitespace-nowrap"><a href="{{ \App\Support\BackNavigation::detailsUrl($request->id) }}" class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800 transition hover:bg-amber-100" aria-label="Review request {{ $request->control_number }}">Review</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-8 text-center">
                            <div class="flex flex-col items-center gap-2">
                                <p class="text-sm font-medium text-slate-700">No requests need rescheduling.</p>
                                <p class="text-xs text-slate-500">All requests are on track or have been resolved.</p>
                            </div>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-6">{{ $requests->links() }}</div>
    </div>
</div>
<script>
    document.querySelectorAll('[data-request-url]').forEach((requestTarget) => {
        requestTarget.addEventListener('click', () => { window.location.href = requestTarget.dataset.requestUrl; });
        requestTarget.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); window.location.href = requestTarget.dataset.requestUrl; }
        });
    });
</script>
@endsection
