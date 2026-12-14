{{-- FIX-08: shared review-queue card; IGP shows client, venue and schedule. --}}
<x-review-queue-item
    :href="\App\Support\BackNavigation::detailsUrl($inquiry->id)"
    :reference="$inquiry->control_number"
    :title="$inquiry->name_of_activity"
    :subtitle="($inquiry->organization_name ?: ($inquiry->requester?->office_or_organization ?: 'Individual')) . ' · ' . ($inquiry->contact_person ?: ($inquiry->requester?->name ?? 'Unknown client')) . ($inquiry->contact_number ? ' · ' . $inquiry->contact_number : '')"
    :badge="\App\Support\IgpInquiries::statusLabel($inquiry)"
    :action-label="$button"
    :data-igp-inquiry="$inquiry->control_number">
    <div class="space-y-0.5 text-sm text-slate-600">
        @forelse($inquiry->getVenueScheduleSummaries() as $schedule)
            <p>{{ $schedule['venue'] }} · {{ $schedule['label'] }}</p>
        @empty
            <p>No facility schedule listed</p>
        @endforelse
    </div>
    @if($inquiry->outsider_hold_until && $inquiry->hasActiveOutsiderHold())
        <p class="mt-1 text-xs font-medium text-amber-800">Schedule held until {{ $inquiry->outsider_hold_until->format('M j, Y') }}</p>
    @endif
</x-review-queue-item>
