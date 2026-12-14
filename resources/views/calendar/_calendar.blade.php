@php
    use Illuminate\Support\Str;

    $dashboardData = $dashboardData ?? [];
    $user = auth()->user();
    $role = $dashboardData['role'] ?? ($user ? ($user->isAdmin() ? 'admin' : ($user->isCustodian() ? 'custodian' : ($user->isRequestee() ? 'requestor' : 'guest'))) : 'guest');
    $roleLabel = $dashboardData['roleLabel'] ?? match($role) {
        'guest' => 'Guest',
        'requestor' => 'Requestor',
        'custodian' => 'Custodian',
        'admin' => 'Administrator',
        default => 'User',
    };
    $hideHeader = $dashboardData['hideHeader'] ?? ($hideHeader ?? false);
    $showCreateRequest = $dashboardData['showCreateRequest'] ?? ($showCreateRequest ?? ($user && $user->isRequestee()));
    $showLoginCTA = $dashboardData['showLoginCTA'] ?? ($showLoginCTA ?? ($role === 'guest'));
    $showUsageReports = $dashboardData['showUsageReports'] ?? ($role === 'admin');
    $showExport = $dashboardData['showExport'] ?? ($role === 'admin');
    $showStatsCards = $dashboardData['showStatsCards'] ?? ($user && $user->isRequestee());
    $showRequestList = $dashboardData['showRequestList'] ?? ($user && $user->isRequestee());
    $showVerificationQueue = $dashboardData['showVerificationQueue'] ?? ($user && $user->isCustodian());
    $showUserManagement = $dashboardData['showUserManagement'] ?? ($user && $user->isAdmin());
    $showAuditLogs = $dashboardData['showAuditLogs'] ?? ($user && $user->isAdmin());
    $showHowToRequest = $dashboardData['showHowToRequest'] ?? ($showHowToRequest ?? ($role === 'guest'));
    $showViewOnlyCalendar = $dashboardData['showViewOnlyCalendar'] ?? ($showViewOnlyCalendar ?? ($role === 'guest'));
    $showAvailabilityPanel = $dashboardData['showAvailabilityPanel'] ?? ($showAvailabilityPanel ?? true);
    $dateSelectionMode = (bool) ($dateSelectionMode ?? false) && $user?->isRequestee();
    $stats = $dashboardData['stats'] ?? [
        'upcoming' => 0,
        'pending' => 0,
        'approved' => 0,
    ];
    $personalRequests = $dashboardData['personalRequests'] ?? ($user && $user->isRequestee() ? \App\Models\FacilityRequest::upcomingReservation()->where('requested_by_id', $user->id)->orderByDesc('created_at')->get() : collect([]));
    $verificationQueue = $dashboardData['verificationQueue'] ?? ($user && $user->isCustodian() ? (function() use ($user) {
        if ($user->isCustodianVenue()) {
            $venueNames = $user->venues()->pluck('name');
            if ($venueNames->isEmpty()) return collect([]);
            return \App\Models\FacilityRequest::upcomingReservation()->where(function ($query) use ($venueNames) {
                foreach ($venueNames as $name) {
                    $query->orWhereJsonContains('venue', $name);
                }
            })->orderByDesc('created_at')->get();
        }
        if ($user->isCustodianEquipment()) {
            $equipmentNames = \App\Models\Equipment::where('custodian_id', $user->id)->pluck('name');
            if ($equipmentNames->isEmpty()) return collect([]);
            return \App\Models\FacilityRequest::upcomingReservation()->where(function ($query) use ($equipmentNames) {
                foreach ($equipmentNames as $name) {
                    $query->orWhereJsonContains('equipment', $name);
                }
            })->orderByDesc('created_at')->get();
        }
        return collect([]);
    })() : collect([]));
    $inventoryItems = $dashboardData['inventory'] ?? ($user && $user->isCustodian() ? \App\Models\Equipment::where('custodian_id', $user->id)->get() : collect([]));
    $finalApprovalQueue = $dashboardData['finalApprovalQueue'] ?? $finalApprovalQueue ?? ($role === 'admin' ? \App\Models\FacilityRequest::upcomingReservation()->where('venue_status', 'approved')->where('equipment_status', 'approved')->orderByDesc('created_at')->get() : collect([]));
    $totalCount = $dashboardData['totalCount'] ?? $totalCount ?? ($role === 'admin' ? \App\Models\FacilityRequest::where('venue_status', 'approved')->where('equipment_status', 'approved')->count() : 0);
    $userCount = $dashboardData['userCount'] ?? ($user && $user->isAdmin() ? \App\Models\User::count() : 0);
    $totalRequests = $dashboardData['totalRequests'] ?? ($user && $user->isAdmin() ? \App\Models\FacilityRequest::count() : 0);
@endphp

<div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
    @unless($hideHeader)
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-6">
            <div>
                    <h1 class="text-xl sm:text-2xl font-bold text-gray-800">
                        @if ($role === 'guest') 📅 Facility Calendar
                        @elseif ($role === 'requestor') 📅 Requestor Dashboard
                        @elseif ($role === 'custodian') 🛡️ Custodian Dashboard
                        @elseif ($role === 'admin') 👑 Administrator Dashboard
                        @else 📅 Facility Calendar
                        @endif
                    </h1>
                    <p class="text-sm text-gray-500 mt-1">
                        @switch($role)
                            @case('guest')
                                Review facility and equipment availability before signing in to submit a request.
                                @break
                            @case('requestor')
                                Review facility and equipment availability, track your requests, and submit a new reservation request.
                                @break
                            @case('custodian')
                                Review verification tasks for your assigned facilities or equipment and keep inventory status updated.
                                @break
                            @case('admin')
                                View governance summaries, operational oversight, and audit-ready system details for facility administration.
                                @break
                            @default
                                View the facility calendar and system summaries appropriate for your role.
                        @endswitch
                    </p>
            </div>

            <div class="flex flex-wrap gap-3 items-center justify-end">
                @if ($showLoginCTA)
                    <a href="{{ route('login') }}" class="inline-flex items-center gap-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold px-4 py-2 rounded-lg transition">
                        Login to Request
                    </a>
                @endif

                @if ($showCreateRequest)
                    <a href="{{ route('requestor.index', ['tab' => 'create']) }}" class="inline-flex items-center gap-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold px-4 py-2 rounded-lg transition">
                        Create Request
                    </a>
                @endif

                @if ($showExport)
                    <a href="{{ route('supply-office.export') }}" class="inline-flex items-center gap-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold px-4 py-2 rounded-lg transition">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M12 12v8m-4-4l4 4 4-4M8 4h8M8 8h8" />
                        </svg>
                        Export CSV
                    </a>
                @endif

                @if ($showUsageReports)
                    <a href="{{ route('supply-office.usage-reports') }}" class="inline-flex items-center gap-2 bg-purple-600 hover:bg-purple-700 text-white text-sm font-semibold px-4 py-2 rounded-lg transition">
                        Usage Reports
                    </a>
                @endif
            </div>
        </div>
    @endunless

    @if ($showStatsCards)
        <div class="grid grid-cols-1 gap-4 md:grid-cols-3 mb-6">
            <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">My Upcoming</p>
                <p class="mt-3 text-3xl font-semibold text-slate-900">{{ $stats['upcoming'] }}</p>
            </div>
            <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">My Pending</p>
                <p class="mt-3 text-3xl font-semibold text-amber-600">{{ $stats['pending'] }}</p>
            </div>
            <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">My Approved</p>
                <p class="mt-3 text-3xl font-semibold text-emerald-700">{{ $stats['approved'] }}</p>
            </div>
        </div>
    @endif

    @if ($showRequestList)
        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4 mb-6">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">My Requests</h2>
                    <p class="text-sm text-slate-500">A quick summary of requests submitted under your account.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" data-action="clear-request-filter" class="inline-flex items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 px-4 py-2 text-sm font-semibold transition hover:bg-slate-50">
                        Clear Filter
                    </button>
                    <a href="{{ route('requestor.index', ['tab' => 'create']) }}" class="inline-flex items-center gap-2 rounded-full bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 text-sm font-semibold transition">
                        Submit New Request
                    </a>
                </div>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm text-left">
                    <thead class="bg-slate-100 text-slate-700 uppercase tracking-[0.12em] text-xs">
                        <tr>
                            <th class="px-4 py-3">Control #</th>
                            <th class="px-4 py-3">Activity</th>
                            <th class="px-4 py-3">Facility Schedules</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 bg-white">
                        @forelse ($personalRequests as $request)
                            <tr data-request-row data-status="{{ $request->status }}" data-returned="{{ $request->equipment_returned_status ?? '' }}" data-upcoming="{{ $request->start_date && $request->start_date->toDateString() >= now()->toDateString() ? 'true' : 'false' }}">
                                <td class="px-4 py-3 font-medium text-slate-800">{{ $request->control_number }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ Str::limit($request->name_of_activity, 36) }}</td>
                                <td class="px-4 py-3 text-slate-600">
                                    @foreach($request->getVenueScheduleSummaries() as $schedule)
                                        <p>{{ $schedule['venue'] }}: {{ $schedule['label'] }}</p>
                                    @endforeach
                                </td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $request->status === 'approved' ? 'bg-emerald-100 text-emerald-700' : ($request->status === 'pending' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-700') }}">
                                        {{ $request->status === 'needs_reschedule' ? 'Needs Reschedule' : ucfirst($request->status) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ \App\Support\BackNavigation::detailsUrl($request->id) }}" class="inline-flex items-center justify-center rounded-full border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-100">View</a>
                                        @if($request->isEditableByRequestor())
                                            <a href="{{ route('requestor.edit', $request->id) }}" class="inline-flex items-center justify-center rounded-full border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-100">Edit</a>
                                            <form method="POST" action="{{ route('requestor.destroy') }}" class="inline-flex" data-swal-confirm data-swal-title="Delete this pending request?" data-swal-text="This action will permanently remove the pending request record." data-swal-confirm-text="Yes, delete it" data-swal-confirm-color="#dc2626">
                                                @csrf
                                                <input type="hidden" name="id" value="{{ $request->id }}">
                                                <button type="submit" class="inline-flex items-center justify-center rounded-full border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700 transition hover:bg-red-100">Delete</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center">
                                    <div class="flex flex-col items-center gap-2">
                                        <p class="text-sm font-medium text-slate-700">No requests found.</p>
                                        <p class="text-xs text-slate-500">Your request list is empty. Create a new request to get started.</p>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($showVerificationQueue)
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 mb-6">
            <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Verification Queue</p>
                <p class="mt-3 text-3xl font-semibold text-slate-900">{{ $verificationQueue->count() }}</p>
                <p class="mt-2 text-sm text-slate-500">Requests pending your initial custodial verification.</p>
            </div>
            <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Inventory Status</p>
                <div class="mt-3 space-y-3">
                    @if ($inventoryItems->isEmpty())
                        <p class="text-sm text-slate-500">No equipment assigned to your custodial area yet.</p>
                    @else
                        @foreach ($inventoryItems as $item)
                            <div class="flex items-center justify-between gap-3 rounded-2xl bg-slate-50 px-4 py-3">
                                <div>
                                    <p class="text-sm font-semibold text-slate-800">{{ $item->name }}</p>
                                    <p class="text-xs text-slate-500">Available / Total</p>
                                </div>
                                <span class="text-sm font-semibold text-slate-700">{{ $item->quantity_available }} / {{ $item->quantity }}</span>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4 mb-6">
            <h2 class="text-lg font-semibold text-slate-900">Initial Verification Queue</h2>
            <p class="mt-1 text-sm text-slate-500">Review requests assigned to your custodial responsibilities.</p>
            @if ($verificationQueue->isEmpty())
                <div class="mt-4 rounded-2xl bg-slate-50 p-4 text-center border border-slate-200 shadow-sm">
                    <p class="text-sm font-medium text-slate-700">No requests are currently waiting for your verification.</p>
                    <p class="text-xs text-slate-500 mt-1">Requests will appear here when they need your initial review.</p>
                </div>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm text-left">
                        <thead class="bg-slate-100 text-slate-700 uppercase tracking-[0.12em] text-xs">
                            <tr>
                                <th class="px-4 py-3">Control #</th>
                                <th class="px-4 py-3">Activity</th>
                                <th class="px-4 py-3">Facility Schedules</th>
                                <th class="px-4 py-3">Facility / Equipment</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white">
                            @foreach ($verificationQueue as $request)
                                <tr>
                                    <td class="px-4 py-3 text-slate-700">{{ $request->control_number }}</td>
                                    <td class="px-4 py-3 text-slate-600">{{ Str::limit($request->name_of_activity, 36) }}</td>
                                    <td class="px-4 py-3 text-slate-600">
                                        @foreach($request->getVenueScheduleSummaries() as $schedule)
                                            <p>{{ $schedule['venue'] }}: {{ $schedule['label'] }}</p>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-3 text-slate-600">{{ implode(', ', $request->getVenueNames()) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    @if ($showExport)
        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4 mb-6">
            <h2 class="text-lg font-semibold text-slate-900">Final Approval Queue</h2>
            <p class="mt-1 text-sm text-slate-500">Requests are ready for final approval before being released.</p>
            @if ($totalCount == 0)
                <div class="mt-4 rounded-2xl bg-slate-50 p-4 text-center border border-slate-200 shadow-sm">
                    <p class="text-sm font-medium text-slate-700">No requests are waiting for final approval.</p>
                    <p class="text-xs text-slate-500 mt-1">Requests will appear here when they're ready for your final review.</p>
                </div>
            @else
                <div class="mt-4 overflow-x-auto" id="approval-queue-container">
                    <table class="min-w-full divide-y divide-slate-200 text-sm text-left">
                        <thead class="bg-slate-100 text-slate-700 uppercase tracking-[0.12em] text-xs">
                            <tr>
                                <th class="px-4 py-3">Control #</th>
                                <th class="px-4 py-3">Activity</th>
                                <th class="px-4 py-3">Facility Schedules</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-4 py-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200 bg-white" id="requests-tbody">
                            @foreach ($finalApprovalQueue as $request)
                                <tr data-request-row data-request-id="{{ $request->id }}" data-status="{{ strtolower($request->status) }}" class="group hover:bg-slate-50 transition">
                                    <td class="px-4 py-3 text-slate-700">{{ $request->control_number }}</td>
                                    <td class="px-4 py-3 text-slate-600">{{ Str::limit($request->name_of_activity, 36) }}</td>
                                    <td class="px-4 py-3 text-slate-600">
                                        @foreach($request->getVenueScheduleSummaries() as $schedule)
                                            <p>{{ $schedule['venue'] }}: {{ $schedule['label'] }}</p>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-3">
                                        @if($request->status === 'pending')
                                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-amber-100 text-amber-700">Pending</span>
                                        @elseif($request->status === 'approved')
                                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-emerald-100 text-emerald-700">Approved</span>
                                        @elseif($request->status === 'rejected')
                                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-red-100 text-red-700">Rejected</span>
                                        @elseif($request->status === 'needs_reschedule')
                                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-amber-100 text-amber-700">Needs Reschedule</span>
                                        @else
                                            <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold bg-slate-100 text-slate-700">{{ ucfirst(str_replace('_', ' ', (string) $request->status)) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <a href="{{ \App\Support\BackNavigation::detailsUrl($request->id) }}" class="inline-flex items-center justify-center rounded-full border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-100">
                                            View
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <div id="no-filter-results" class="hidden mt-4 rounded-2xl bg-slate-50 p-4 text-center text-sm text-slate-600 border border-slate-200 shadow-sm">
                        <p class="font-medium text-slate-700">No matching requests found.</p>
                        <p class="text-xs text-slate-500 mt-1">Try adjusting your filters or search criteria.</p>
                    </div>
                </div>
            @endif
        </div>
    @endif

    @if ($showUserManagement || $showAuditLogs)
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 mb-6">
            @if ($showUserManagement)
                <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">User Management</p>
                    <p class="mt-3 text-3xl font-semibold text-slate-900">{{ $userCount }}</p>
                    <p class="mt-2 text-sm text-slate-500">Total users registered in the system.</p>
                </div>
            @endif
            @if ($showAuditLogs)
                <div class="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">System Audit Logs</p>
                    <p class="mt-3 text-3xl font-semibold text-slate-900">{{ $totalRequests }}</p>
                    <p class="mt-2 text-sm text-slate-500">Audit-ready summary of recent facility request activity.</p>
                    <a href="{{ route('supply-office.audit-logs') }}" class="mt-3 inline-flex items-center gap-2 text-sm font-semibold text-blue-600 hover:text-blue-700">
                        View Audit Logs →
                    </a>
                </div>
            @endif
        </div>
    @endif

    {{-- Calendar in a Google Calendar-style layout: legend sidebar, clean grid, colored event chips. --}}
    <div class="gcal-shell">
            @unless($dateSelectionMode)
                <aside class="gcal-sidebar" aria-label="Calendar legend">
                    <p class="text-xs leading-5 gcal-muted-text">
                        @if($user && $user->isCustodianVenue())
                            Review bookings and tentative requests for your assigned facility. Use the request workflow to confirm availability or report a conflict.
                        @elseif($user && $user->isCustodianEquipment())
                            Review facility schedules for context. Confirm equipment availability in your assigned equipment review queue.
                        @elseif($user && $user->isAdmin())
                            Review approved bookings and tentative requests to assess schedule conflicts and coordinate availability.
                        @elseif($user && $user->isRequestee())
                            Review facility bookings and tentative requests before submitting your reservation request.
                        @else
                            Review approved bookings and pending requests as availability context before contacting the Supply Office.
                        @endif
                    </p>

                    <div class="mt-5">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="gcal-side-heading">Facilities</h3>
                            <button type="button" class="gcal-filter-reset hidden" data-filter-reset>Show all</button>
                        </div>
                        <p class="mt-1 text-xs gcal-muted-text">Click an item to show or hide it.</p>
                        <ul class="gcal-legend-list">
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="venue" data-filter-key="chic" aria-pressed="true"><span class="gcal-swatch" style="--gcal-swatch: #dc2626;"></span><span>CHIC</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="venue" data-filter-key="balay" aria-pressed="true"><span class="gcal-swatch" style="--gcal-swatch: #2563eb;"></span><span>Balay Alumni</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="venue" data-filter-key="gym" aria-pressed="true"><span class="gcal-swatch" style="--gcal-swatch: #92400e;"></span><span>Gym</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="venue" data-filter-key="courts" aria-pressed="true"><span class="gcal-swatch" style="--gcal-swatch: #16a34a;"></span><span>Covered Courts / Oval</span></button></li>
                        </ul>
                    </div>

                    <div class="mt-5">
                        <h3 class="gcal-side-heading">Status</h3>
                        <ul class="gcal-legend-list">
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="approved" aria-pressed="true"><span class="gcal-sample gcal-sample--solid"></span><span>Approved booking</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="pending" aria-pressed="true"><span class="gcal-sample gcal-sample--tentative"></span><span>Waiting for review</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="declined" aria-pressed="true"><span class="gcal-sample gcal-sample--declined"></span><span>Rejected / conflict</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="maintenance" aria-pressed="true"><span class="gcal-sample gcal-sample--maintenance"></span><span>Maintenance / closure</span></button></li>
                            <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="requested" aria-pressed="true"><span class="gcal-sample gcal-sample--requested"></span><span>Requested schedule</span></button></li>
                            @if($user && $user->isCustodianVenue())
                                <li><button type="button" class="gcal-side-item gcal-filter" data-filter-group="status" data-filter-key="awaiting" aria-pressed="true"><span class="gcal-sample gcal-sample--awaiting"></span><span>Awaiting facility confirmation</span></button></li>
                            @endif
                        </ul>
                        @if($user && $user->isCustodianVenue())
                            <p class="mt-2 text-xs leading-5 text-amber-900">Tentative request, not an approved booking. Select it to review and confirm availability.</p>
                        @endif
                    </div>

                    <p class="mt-5 text-xs leading-5 gcal-muted-text">No event shown = no request listed for that date; check facility and time availability before submitting.</p>

                    @if($user && $user->isAdmin())
                        <label for="include-cancelled-events" class="mt-4 inline-flex cursor-pointer items-center gap-2 text-sm text-slate-700">
                            <input id="include-cancelled-events" type="checkbox" class="rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                            Show cancelled
                        </label>
                    @endif
                </aside>
            @endunless

            <div class="gcal-main">
                @if($dateSelectionMode)
                    <p class="px-4 pt-3 text-xs leading-5 gcal-muted-text sm:px-5">Select a start date, then an end date. The end date is inclusive; choose the same date twice for a one-day reservation.</p>
                @endif
                <p id="requested-calendar-highlight" class="mx-4 mt-3 hidden rounded-lg border border-cyan-200 bg-cyan-50 px-3 py-2 text-xs font-semibold text-cyan-900 sm:mx-5" aria-live="polite"></p>
                <div id="calendar" class="w-full px-2 pb-3 pt-3 sm:px-4 min-h-[420px] sm:min-h-[520px] lg:min-h-[600px]"></div>
            </div>
    </div>

    <meta name="login-route" content="{{ route('login') }}">

    <div id="requestDetailsModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 overflow-y-auto flex items-start sm:items-center justify-center p-4" onclick="if(event.target.id === 'requestDetailsModal') closeRequestDetailsModal();">
        <div class="w-full max-w-3xl sm:max-w-4xl rounded-3xl bg-white shadow-2xl overflow-hidden">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between border-b border-slate-200 px-4 py-4 sm:px-6">
                <div>
                    <h2 id="requestDetailsModalTitle" class="text-lg font-semibold text-slate-900">Request Details</h2>
                    <p id="requestDetailsModalSubtitle" class="text-sm text-slate-500">Loading request information...</p>
                </div>
                <button type="button" class="text-slate-500 hover:text-slate-900" onclick="closeRequestDetailsModal(); event.stopPropagation();" aria-label="Close request details modal">×</button>
            </div>
            <div id="requestDetailsModalBody" class="max-h-[85vh] overflow-y-auto px-4 py-6 sm:px-6 sm:py-6 text-slate-700">
                <div class="text-center py-10 text-slate-600">Loading request details…</div>
            </div>
            <div id="requestDetailsModalFooter" class="flex items-center justify-end gap-3 px-6 py-4 border-t border-slate-200 bg-slate-50">
                <button type="button" class="px-4 py-2 text-sm font-semibold text-slate-700 bg-white border border-slate-300 rounded-lg hover:bg-slate-50 transition" onclick="closeRequestDetailsModal();">Close</button>
                <button type="button" id="rejectButton" class="hidden" onclick="rejectRequest(this.dataset.requestId);">Reject</button>
                <button type="button" id="approveButton" class="hidden" onclick="approveRequest(this.dataset.requestId);">Approve</button>
            </div>
        </div>
    </div>

    <script>
        const loginRoute = document.querySelector('meta[name="login-route"]')?.getAttribute('content') || '/login';
        const facilityRequestApiBase = '/api-test/facility-requests';

        async function openRequestDetails(requestId) {
            const modal = document.getElementById('requestDetailsModal');
            const body = document.getElementById('requestDetailsModalBody');
            const title = document.getElementById('requestDetailsModalTitle');
            const subtitle = document.getElementById('requestDetailsModalSubtitle');
            if (!modal || !body || !title || !subtitle) return;

            modal.classList.remove('hidden');
            title.textContent = 'Request Details';
            subtitle.textContent = 'Loading request information...';
            body.innerHTML = '<div class="text-center py-10 text-slate-600">Loading request details…</div>';

            try {
                // Use the browser session (cookies) with CSRF token instead of a token from localStorage.
                const response = await fetch(`${facilityRequestApiBase}/${requestId}`, {
                    redirect: 'error',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                    },
                    credentials: 'same-origin'
                });

                const responseText = await response.text();
                const contentType = response.headers.get('content-type') || '';
                const looksLikeHtml = responseText.trim().startsWith('<');

                if (!response.ok) {
                    if (response.status === 401 || response.status === 403) {
                        throw new Error(response.status === 401
                            ? 'Your session has expired. Please log in again and reopen request details.'
                            : 'You are not authorized to view this request.');
                    }
                    let message = `Failed to load request details (${response.status}).`;
                    if (contentType.includes('application/json')) {
                        const errorJson = JSON.parse(responseText || '{}');
                        message = errorJson.error || errorJson.message || message;
                    } else if (looksLikeHtml) {
                        message = 'Request details endpoint returned HTML. Please verify the API route and authentication state.';
                    }
                    throw new Error(message);
                }

                if (!contentType.includes('application/json')) {
                    if (looksLikeHtml) {
                        throw new Error('Expected JSON but received HTML from the request details API.');
                    }
                    throw new Error('Expected JSON response from the request details API.');
                }

                const request = JSON.parse(responseText);
                title.textContent = `Request #${request.control_number || request.id}`;
                subtitle.textContent = request.status ? `Status: ${request.status}` : 'Status unavailable';
                body.innerHTML = renderRequestDetails(request);

                // Calendar cards are read-only context. Workflow decisions stay in the sidebar workflow queue.
                const approveBtn = document.getElementById('approveButton');
                const rejectBtn = document.getElementById('rejectButton');
                if (approveBtn && rejectBtn) {
                    approveBtn.dataset.requestId = requestId;
                    rejectBtn.dataset.requestId = requestId;
                    approveBtn.classList.add('hidden');
                    rejectBtn.classList.add('hidden');
                    approveBtn.style.display = 'none';
                    rejectBtn.style.display = 'none';
                }
            } catch (error) {
                const errDiv = document.createElement('div');
                errDiv.className = 'rounded-2xl border border-red-200 bg-red-50 p-6 text-sm text-red-700';
                errDiv.textContent = error.message || 'An error occurred while loading request details.';
                body.innerHTML = '';
                body.appendChild(errDiv);
            }
        }

        function closeRequestDetailsModal() {
            const modal = document.getElementById('requestDetailsModal');
            if (modal) {
                modal.classList.add('hidden');
            }
        }

        async function approveRequest(requestId) {
            const result = await Swal.fire({
                title: 'Final Approval',
                text: 'Are you sure you want to grant final approval for this request? This action cannot be undone.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, Approve it!',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#059669',
                cancelButtonColor: '#9CA3AF',
                reverseButtons: false
            });

            if (!result.isConfirmed) return;

            try {
                // Use session cookie auth; include CSRF token. Do not rely on localStorage tokens.
                const response = await fetch(`${facilityRequestApiBase}/${requestId}/approve`, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                    },
                    credentials: 'same-origin'
                });

                if (response.ok) {
                    await Swal.fire({
                        title: 'Success!',
                        text: 'Request approved successfully!',
                        icon: 'success',
                        confirmButtonColor: '#059669',
                        timer: 2000,
                        timerProgressBar: true
                    });
                    closeRequestDetailsModal();
                    location.reload(); // Refresh to update the table
                } else {
                    const error = await response.json();
                    await Swal.fire({
                        title: 'Error',
                        text: 'Failed to approve: ' + (error.message || 'Unknown error'),
                        icon: 'error',
                        confirmButtonColor: '#059669'
                    });
                }
            } catch (error) {
                await Swal.fire({
                    title: 'Error',
                    text: 'Error: ' + error.message,
                    icon: 'error',
                    confirmButtonColor: '#059669'
                });
            }
        }

        async function rejectRequest(requestId) {
            const result = await Swal.fire({
                title: 'Reject Request',
                input: 'textarea',
                inputLabel: 'Rejection Reason',
                inputPlaceholder: 'Please provide a reason for rejection...',
                inputAttributes: {
                    'aria-label': 'Rejection reason'
                },
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Yes, Reject it!',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#DC2626',
                cancelButtonColor: '#9CA3AF',
                reverseButtons: false,
                inputValidator: (value) => {
                    if (!value) {
                        return 'Please provide a reason for rejection!';
                    }
                }
            });

            if (!result.isConfirmed) return;

            const reason = result.value;
            try {
                // Use session cookie auth; include CSRF token. Do not rely on localStorage tokens.
                const response = await fetch(`${facilityRequestApiBase}/${requestId}/reject`, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({ reason }),
                    credentials: 'same-origin'
                });

                if (response.ok) {
                    await Swal.fire({
                        title: 'Success!',
                        text: 'Request rejected successfully!',
                        icon: 'success',
                        confirmButtonColor: '#059669',
                        timer: 2000,
                        timerProgressBar: true
                    });
                    closeRequestDetailsModal();
                    location.reload(); // Refresh to update the table
                } else {
                    const error = await response.json();
                    await Swal.fire({
                        title: 'Error',
                        text: 'Failed to reject: ' + (error.message || 'Unknown error'),
                        icon: 'error',
                        confirmButtonColor: '#059669'
                    });
                }
            } catch (error) {
                await Swal.fire({
                    title: 'Error',
                    text: 'Error: ' + error.message,
                    icon: 'error',
                    confirmButtonColor: '#059669'
                });
            }
        }

        function renderRequestDetails(request) {
            const escapeHtml = (value) => {
                const element = document.createElement('div');
                element.textContent = String(value ?? '');
                return element.innerHTML;
            };
            const equipmentList = request.equipment ? request.equipment.map(item => `<li class="mb-2"><span class="font-semibold text-slate-800">${escapeHtml(item.name)}</span> &times; ${escapeHtml(item.quantity)}</li>`).join('') : '<li class="text-slate-500">No equipment items attached.</li>';
            const venue = escapeHtml(Array.isArray(request.venue)
                ? (request.venue.join(', ') || 'N/A')
                : (request.venue?.name || request.venue || 'N/A'));
            const formatRequestDate = (value) => {
                const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
                return match ? `${match[2]}/${match[3]}/${match[1]}` : (value || 'N/A');
            };
            const date = escapeHtml(formatRequestDate(request.start_date));
            const endDate = escapeHtml(formatRequestDate(request.end_date || request.start_date));
            const dateRange = date === endDate ? date : `${date} – ${endDate}`;
            const startTime = escapeHtml(request.start_time || 'N/A');
            const endTime = escapeHtml(request.end_time || 'N/A');
            const activity = escapeHtml(request.name_of_activity || 'N/A');
            const participants = escapeHtml(request.expected_participants || 'N/A');
            const priority = escapeHtml(request.priority || 'regular');
            const status = escapeHtml(request.status || 'N/A');
            const controlNumber = escapeHtml(request.control_number || 'N/A');
            const requestorDetails = request.requestor || {};
            const requestorType = String(requestorDetails.type || request.user?.requestor_type || '').toLowerCase();
            const requestContext = String(request.request_context || requestorDetails.context || '').toLowerCase();
            const requestorName = requestorDetails.name || request.user?.name || 'N/A';
            const requestorFields = [
                ['Requestor', requestorName],
                ['Requestor type', ({
                    student: requestContext === 'student_organization' ? 'Student organization' : 'Student',
                    student_organization: 'Student organization',
                    faculty: 'Faculty',
                    staff: 'Staff',
                    outsider: 'Outside organization'
                })[requestorType] || 'N/A']
            ];
            if (requestorType === 'student' || requestorType === 'faculty' || requestorType === 'staff') {
                requestorFields.push(['Department', requestorDetails.department || request.department || 'N/A']);
            }
            if ((requestorType === 'student' && requestContext === 'student_organization')
                || requestorType === 'student_organization'
                || requestorType === 'outsider') {
                requestorFields.push(['Organization', requestorDetails.organization || request.organization_name || 'N/A']);
            }
            if (requestorType === 'faculty' || requestorType === 'staff') {
                requestorFields.push(['Position', requestorDetails.position || 'N/A']);
            }
            if (requestorType === 'outsider' && requestorDetails.organization_type) {
                requestorFields.push(['Organization type', requestorDetails.organization_type]);
            }
            const requestorDetailsHtml = requestorFields.map(([label, value]) => `
                <div>
                    <label class="block text-sm font-semibold text-slate-700 mb-2">${escapeHtml(label)}</label>
                    <input type="text" value="${escapeHtml(value)}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                </div>
            `).join('');

            const supplyOfficeReview = String(request.supply_office_review_status || '').toLowerCase() === 'pending'
                && String(request.venue_status || '').toLowerCase() === 'approved';
            if (supplyOfficeReview) {
                const venueNames = Array.isArray(request.venue)
                    ? request.venue.map(name => escapeHtml(name)).join(', ') || 'N/A'
                    : escapeHtml(request.venue?.name || request.venue || 'N/A');
                const startDateValue = request.start_date || '';
                const endDateValue = request.end_date || startDateValue;
                const formatDate = (value) => {
                    if (!value) return 'N/A';
                    const dateMatch = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
                    if (!dateMatch) return String(value);
                    const [, year, month, day] = dateMatch;
                    const date = new Date(Number(year), Number(month) - 1, Number(day), 12, 0, 0);
                    if (Number.isNaN(date.getTime())) return 'N/A';
                    return new Intl.DateTimeFormat('en-US', { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'Asia/Manila' }).format(date);
                };
                const formatTime = (value) => {
                    if (!value) return 'N/A';
                    const text = String(value).trim().toUpperCase();
                    const twelveHourMatch = text.match(/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)$/);
                    if (twelveHourMatch) {
                        let hours = Number(twelveHourMatch[1]);
                        const minutes = Number(twelveHourMatch[2]);
                        const period = twelveHourMatch[3];
                        if (hours < 1 || hours > 12 || minutes > 59) return 'N/A';
                        if (period === 'PM' && hours !== 12) hours += 12;
                        if (period === 'AM' && hours === 12) hours = 0;
                        return (hours % 12 || 12) + ':' + String(minutes).padStart(2, '0') + ' ' + period;
                    }
                    const twentyFourHourMatch = text.match(/^(\d{1,2}):(\d{2})(?::\d{2})?$/);
                    if (!twentyFourHourMatch) return text || 'N/A';
                    let hours = Number(twentyFourHourMatch[1]);
                    const minutes = Number(twentyFourHourMatch[2]);
                    if (hours > 23 || minutes > 59) return 'N/A';
                    const period = hours >= 12 ? 'PM' : 'AM';
                    hours = hours % 12 || 12;
                    return hours + ':' + String(minutes).padStart(2, '0') + ' ' + period;
                };

                return `
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-5">
                        <div class="mb-4">
                            <p class="text-sm font-semibold text-amber-800">Supply Office Availability Review</p>
                            <p class="mt-1 text-xs text-amber-700">Schedule details only. Confirm availability in the Supply Office workflow.</p>
                        </div>
                        <dl class="grid gap-4 sm:grid-cols-2">
                            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Facility</dt><dd class="mt-1 text-sm font-bold text-slate-900">${venueNames}</dd></div>
                            <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Date</dt><dd class="mt-1 text-sm font-bold text-slate-900">${escapeHtml(formatDate(startDateValue))}${endDateValue && endDateValue !== startDateValue ? ` – ${escapeHtml(formatDate(endDateValue))}` : ''}</dd></div>
                            <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Time</dt><dd class="mt-1 text-sm font-bold text-slate-900">${escapeHtml(formatTime(request.start_time))} – ${escapeHtml(formatTime(request.end_time))}</dd></div>
                        </dl>
                    </div>
                `;
            }

            return `
                <form class="space-y-6">
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Activity Name</label>
                                <input type="text" value="${activity}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            ${requestorDetailsHtml}
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Expected Participants</label>
                                <input type="number" value="${participants}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Requested Date(s)</label>
                                <input type="text" value="${dateRange}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Start Time</label>
                                <input type="time" value="${startTime}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">End Time</label>
                                <input type="time" value="${endTime}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                        </div>
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Facility</label>
                                <input type="text" value="${venue}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Priority</label>
                                <input type="text" value="${priority.charAt(0).toUpperCase() + priority.slice(1)}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Status</label>
                                <input type="text" value="${status.charAt(0).toUpperCase() + status.slice(1)}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-2">Control Number</label>
                                <input type="text" value="${controlNumber}" readonly class="w-full px-3 py-2 border border-slate-300 rounded-lg bg-slate-50 text-slate-700">
                            </div>
                        </div>
                    </div>
                    <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5">
                        <label class="block text-sm font-semibold text-slate-700 mb-4">Equipment & Supplies</label>
                        <ul class="list-disc list-inside text-slate-700">${equipmentList}</ul>
                    </div>
                </form>
            `;
        }
    </script>

    <!-- Modal for "No Reservation" message -->
    <div id="noReservationModal" class="hidden fixed inset-0 bg-black bg-opacity-50 z-50 flex items-center justify-center" onclick="if(event.target.id === 'noReservationModal') document.getElementById('noReservationModal').classList.add('hidden');">
        <div class="bg-white rounded-lg p-6 max-w-sm mx-4 shadow-xl">
            <div class="text-center">
                <div class="text-5xl mb-4">📅</div>
                <h2 class="text-xl font-bold text-gray-800 mb-2">Availability Check</h2>
                <p class="text-gray-600 mb-6">There are no public requests on this date. The facility appears available for a new reservation request.</p>
                @if ($role === 'requestor')
                    <a href="{{ route('requestor.index', ['tab' => 'create']) }}" class="inline-flex items-center justify-center bg-emerald-600 hover:bg-emerald-700 text-white px-6 py-2 rounded-lg font-semibold transition">
                        Create Request
                    </a>
                @elseif ($role === 'guest')
                    <a href="{{ route('login') }}" class="inline-flex items-center justify-center bg-blue-600 hover:bg-blue-700 text-white px-6 py-2 rounded-lg font-semibold transition">
                        Login to Submit a Request
                    </a>
                @else
                    <button onclick="document.getElementById('noReservationModal').classList.add('hidden')" class="bg-gray-300 hover:bg-gray-400 text-gray-800 px-6 py-2 rounded-lg font-semibold transition">
                        Close
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- FullCalendar CSS -->

<style>
/* Event styling based on status */
.rejected-event {
    opacity: 0.75 !important;
    border-style: solid !important;
    text-decoration: line-through !important;
}

.pending-event {
    opacity: 0.95 !important;
    border-style: dashed !important;
}

.approved-event {
    opacity: 1 !important;
    font-weight: 700 !important;
}

.needs-reschedule-event {
    opacity: 0.96 !important;
    box-shadow: inset 0 0 0 1px rgba(234, 88, 12, 0.4) !important;
}

.awaiting-venue-confirmation-event {
    border-style: dashed !important;
    box-shadow: inset 0 0 0 1px rgba(217, 119, 6, 0.45) !important;
}

.neutral-event {
    opacity: 0.9 !important;
}

/* Keep event content clipped within the event area */
.fc-event-main,
.fc-event-main-frame,
.fc-event-title-container,
.fc-event-title,
.fc-event-time,
.fc-event-label,
.fc-event-body,
.fc-event-line,
.fc-event-meta-line,
.fc-event-meta-item {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
}

.fc-event-main-frame {
    width: 100%;
}

.fc-event-compact {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: normal;
}

.fc-event-label {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.fc-event-meta-line {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.fc-event-meta-item {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
}

.legend-item {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    margin-right: 1rem;
    margin-bottom: 0.5rem;
}

.legend-color {
    width: 1rem;
    height: 1rem;
    border-radius: 0.25rem;
    border: 1px solid #e5e7eb;
}

/* FullCalendar Button Styling */
.fc-button-primary {
    background-color: #f3f4f6 !important;
    border-color: #d1d5db !important;
    color: #6b7280 !important;
    border-radius: 8px !important;
    padding: 6px 14px !important;
    font-weight: 500 !important;
    text-transform: none !important;
    letter-spacing: normal !important;
    transition: all 0.2s ease !important;
}

.fc-button-primary:hover:not(.fc-button-active) {
    background-color: #e5e7eb !important;
    border-color: #d1d5db !important;
}

.fc-button-primary.fc-button-active,
.fc-button-primary:active {
    background-color: #fbbf24 !important;
    border-color: #fbbf24 !important;
    color: #1e293b !important;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1) !important;
}

.fc-button-primary.fc-button-active:hover,
.fc-button-primary:active:hover {
    background-color: #fcd34d !important;
    border-color: #fcd34d !important;
}

/* Enhanced FullCalendar Styling */
.fc {
    font-family: inherit !important;
}

.fc-toolbar-title {
    font-size: 1.25rem !important;
    font-weight: 700 !important;
    color: #1e293b !important;
    letter-spacing: -0.02em !important;
}

@media (min-width: 640px) {
    .fc-toolbar-title {
        font-size: 1.5rem !important;
    }
}

.fc-col-header-cell {
    background-color: #1e293b !important;
    color: #fef08a !important;
    font-weight: 700 !important;
    padding: 12px 4px !important;
}

.fc-daygrid-day {
    border-color: #e5e7eb !important;
}

.fc-daygrid-day:hover {
    background-color: #f1f5f9 !important;
}

.fc .fc-daygrid-day.fc-today {
    background-color: #f0fdf4 !important;
    box-shadow: inset 0 0 0 2px rgba(34, 197, 94, 0.75) !important;
}

.fc .fc-daygrid-day.fc-today .fc-daygrid-day-number {
    background: rgba(34, 197, 94, 0.12) !important;
    color: #166534 !important;
    border: 1px solid rgba(34, 197, 94, 0.24) !important;
    border-radius: 9999px !important;
    padding: 4px 8px !important;
}

/* ============================================
   HIGH-DENSITY CALENDAR LAYOUT
   ============================================ */

/* Day Cell Container - Compact Layout */
.fc-daygrid-day {
    position: relative;
    vertical-align: top !important;
    padding: 0 !important;
    background-color: #ffffff !important;
    border: 1px solid #e5e7eb !important;
}

.fc-daygrid-day.fc-day-other {
    background-color: #f9fafb !important;
}

.fc-daygrid-day.fc-day-weekend,
.fc-timegrid-col.fc-day-sat,
.fc-timegrid-col.fc-day-sun,
.fc-daygrid-day.fc-day-weekend .fc-daygrid-day-number,
.fc-daygrid-day.fc-day-weekend .fc-daygrid-day-frame {
    background-color: #ffffff !important;
    color: inherit !important;
}

.activity-marquee-viewport {
    display: block;
    width: 100%;
    min-width: 0;
    overflow: hidden;
    white-space: nowrap;
}

.activity-name {
    display: inline-block;
    white-space: nowrap;
}

.activity-name.is-overflowing {
    --event-scroll-distance: -40px;
    display: inline-block;
    animation: event-label-marquee var(--event-marquee-duration, 9s) linear infinite;
    will-change: transform;
}

.venue-marquee-viewport {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    vertical-align: bottom;
}

.venue-name {
    display: inline-block;
    white-space: nowrap;
}

.activity-name.is-overflowing,
.venue-name.is-overflowing {
    text-overflow: clip !important;
}

.venue-name.is-overflowing {
    --event-scroll-distance: -40px;
    display: inline-block;
    animation: event-label-marquee var(--event-marquee-duration, 10s) linear infinite;
    will-change: transform;
}

@keyframes event-label-marquee {
    0%, 12% { transform: translateX(0); }
    88%, 100% { transform: translateX(var(--event-scroll-distance)); }
}

.venue-name {
    font-weight: 800;
}

.venue-chic { color: #dc2626; }
.venue-balay { color: #2563eb; }
.venue-oval { color: #16a34a; }
.venue-gymnasium { color: #92400e; }
.venue-covered-court { color: #16a34a; }
.venue-volleyball { color: #0891b2; }
.venue-other { color: #475569; }

@media (prefers-reduced-motion: reduce) {
    .activity-name.is-overflowing,
    .venue-name.is-overflowing {
        animation: none;
    }
}

/* Day Cell Inner Container */
.fc-daygrid-day-inner {
    display: flex;
    flex-direction: column;
    height: 100%;
    padding: 4px 6px !important;
    gap: 2px;
}

/* Day Cell Frame */
.fc-daygrid-day-frame {
    display: flex;
    flex-direction: column;
    height: 100% !important;
}

/* Date Number Header */
.fc-daygrid-day-number {
    padding: 4px 6px !important;
    font-weight: 700 !important;
    font-size: 1rem !important;
    color: #1f2937 !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 4px;
    margin-bottom: 3px !important;
    border-bottom: 1px solid #e5e7eb;
    position: relative;
}

/* Weekend dates keep the same neutral background as weekdays while preserving labels */
.fc-day-weekend .fc-daygrid-day-number {
    background-color: #ffffff !important;
    color: #1f2937 !important;
}

/* Status Icons Container (Pending/Conflict) */
.day-status-icons {
    display: flex;
    gap: 2px;
    flex-shrink: 0;
}

.status-icon {
    width: 14px;
    height: 14px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 8px;
    color: white;
    font-weight: bold;
    flex-shrink: 0;
}

.status-icon.pending {
    background-color: #f59e0b;
}

.status-icon.conflict {
    background-color: #dc2626;
}

.status-icon.approved {
    background-color: #10b981;
}

.status-icon.rejected {
    background-color: #ef4444;
}

.status-icon.review {
    background-color: #2563eb;
}

.event-status-badge {
    margin-left: 0;
    border-radius: 9999px;
    padding: 0.12rem 0.42rem;
    font-size: 0.65rem;
    line-height: 1.2;
    font-weight: 700;
    letter-spacing: 0.02em;
    white-space: nowrap;
    border: 1px solid transparent;
    align-self: flex-start;
}

.event-status-badge.status-approved {
    background: rgba(16, 185, 129, 0.12);
    color: #065f46;
    border-color: rgba(16, 185, 129, 0.24);
}

.event-status-badge.status-pending {
    background: rgba(245, 158, 11, 0.12);
    color: #92400e;
    border-color: rgba(245, 158, 11, 0.26);
}

.event-status-badge.status-awaiting-venue-confirmation {
    background: #fef3c7;
    color: #78350f;
    border-color: #f59e0b;
}

.event-status-badge.status-rejected,
.event-status-badge.status-conflict,
.event-status-badge.status-urgent {
    background: rgba(239, 68, 68, 0.12);
    color: #991b1b;
    border-color: rgba(239, 68, 68, 0.24);
}

.event-status-badge.status-needs-reschedule {
    background: rgba(249, 115, 22, 0.12);
    color: #9a4d00;
    border-color: rgba(249, 115, 22, 0.22);
}

.event-status-badge.status-completed {
    background: rgba(148, 163, 184, 0.14);
    color: #334155;
    border-color: rgba(148, 163, 184, 0.26);
}

.event-status-badge.status-neutral {
    background: rgba(100, 116, 139, 0.12);
    color: #334155;
    border-color: rgba(100, 116, 139, 0.2);
}

.fc-event-text {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    min-width: 0;
}

.fc-event-body {
    display: flex;
    flex-direction: column;
    min-width: 0;
    flex: 1;
}

.fc-event-line {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.18rem;
    min-width: 0;
}

.fc-event-line .fc-event-label {
    width: 100%;
}

.fc-event-meta-line {
    display: flex;
    flex-wrap: wrap;
    gap: 0.08rem 0.4rem;
    font-size: 0.7rem;
    line-height: 1.28;
    opacity: 0.92;
    min-width: 0;
    margin-top: 0.02rem;
}

.fc-event-meta-item {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 100%;
}

/* Events List Container - Compact */
.fc-daygrid-day-events {
    display: flex;
    flex-direction: column;
    gap: 1px !important;
    flex: 1 !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding: 0 !important;
    max-height: calc(100% - 30px);
    min-height: 0;
}

/* Individual Event in High-Density Mode */
.fc-event {
    cursor: pointer;
    transition: all 0.2s ease;
    border-radius: 4px !important;
    margin: 0 !important;
    padding: 0 !important;
    font-size: 0.85rem !important;
    line-height: 1.2 !important;
    display: block !important;
    gap: 0;
    flex: none !important;
    /* Allow FullCalendar's native positioning to work correctly */
    /* position: NOT static - let FullCalendar use absolute positioning */
    /* height: NOT auto - let FullCalendar calculate based on duration */
    /* width: NOT 100% - let FullCalendar set based on column layout */
    box-shadow: none !important;
}

.fc-timegrid .fc-event {
    display: block !important;
    align-items: initial !important;
    gap: 0 !important;
    flex: none !important;
}

.fc-timegrid-event {
    position: absolute !important;
    box-sizing: border-box !important;
    overflow: hidden !important;
}

.fc-timegrid .fc-event-main {
    height: 100%;
}

/* One hour must always occupy one consistent vertical unit. */
.fc .fc-timegrid-slot {
    height: 60px !important;
}

.fc-timegrid .fc-timegrid-slot-label,
.fc-timegrid .fc-timegrid-col,
.fc-timegrid .fc-timegrid-lane {
    position: relative;
}

.fc-event:hover {
    transform: translateX(1px);
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.12) !important;
}

.fc-timegrid .fc-event:hover {
    transform: none;
}

/* Event Block Content */
.fc-event-compact {
    display: flex;
    align-items: center;
    width: 100%;
    gap: 6px;
    padding: 3px 5px;
    border-radius: 0.75rem;
    color: inherit !important;
    min-width: 0;
    opacity: 1 !important;
}

.fc-event-label {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    flex: 1;
    font-weight: 700;
    color: inherit !important;
    min-width: 0;
    opacity: 1 !important;
}

.fc-event-meta-line {
    color: inherit !important;
    opacity: 1 !important;
}

.fc-event-meta {
    font-size: 0.75rem;
    color: inherit !important;
    opacity: 1 !important;
}

/* Event Title (Truncated) */
.fc-event-title {
    font-weight: 600 !important;
    font-size: 0.8rem !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    flex: 1;
    min-width: 0;
    color: #1f2937 !important;
}

.fc-event-short-title {
    display: inline;
    font-size: 0.8rem;
}

/* Daily Total Participants Badge */
.daily-participants-badge {
    position: absolute;
    top: 4px;
    right: 6px;
    background-color: #1e293b;
    color: #fef08a;
    font-weight: 700;
    font-size: 0.7rem;
    padding: 2px 5px;
    border-radius: 3px;
    min-width: 28px;
    text-align: center;
    z-index: 10;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 2px;
}

.daily-participants-badge small {
    font-size: 0.6rem;
    opacity: 0.9;
}

/* Max Capacity Reached Indicator */
.max-capacity-reached .daily-participants-badge {
    background-color: #dc2626;
    color: #ffffff;
    font-weight: 800;
}

/* Calendar Header & Button Branding */
.fc .fc-toolbar, .fc .fc-toolbar-chunk {
    background-color: #ffffff !important;
}

.fc .fc-button-primary {
    background-color: #1e293b !important;
    color: #fef08a !important;
    border-color: #1e293b !important;
}

.fc .fc-button-primary:not(:disabled):hover,
.fc .fc-button-primary:not(:disabled):focus {
    background-color: #334155 !important;
    color: #fef08a !important;
}

.fc .fc-button-primary.fc-button-active {
    background-color: #fef08a !important;
    color: #1e293b !important;
    border-color: #1e293b !important;
}

.fc .fc-toolbar-title {
    color: #1e293b !important;
    font-weight: 800 !important;
}

.fc .fc-button {
    border-radius: 9999px !important;
}

/* Max Capacity Reached Day */
.max-capacity-reached {
    background-color: #fee2e2 !important;
}

.max-capacity-reached .fc-daygrid-day-number {
    background-color: #fecaca !important;
    color: #991b1b !important;
}

.status-icon.maintenance {
    background-color: #2563eb;
} 

/* Status-based event colors override any venue-driven color mapping */
.fc-event-gymnasium,
.fc-event-chic,
.fc-event-oval,
.fc-event-balay,
.fc-event-covered-court,
.fc-event-volleyball,
.fc-event-other {
    opacity: 1 !important;
}

/* Ensure all events are visible in month view */
.fc .fc-daygrid-event {
    visibility: visible !important;
    opacity: 1 !important;
}

/* Responsive Calendar */
#calendar {
    min-height: auto !important;
}

.fc {
    min-height: auto !important;
}

@media (max-width: 640px) {
    .fc-toolbar {
        flex-direction: column;
        gap: 12px !important;
    }
    
    .fc-toolbar-title {
        font-size: 1.125rem !important;
    }
    
    .fc .fc-button {
        font-size: 0.75rem;
        padding: 0.4rem 0.6rem;
    }

    .fc-event-compact {
        font-size: 0.75rem !important;
        padding: 1px 3px !important;
    }

    .fc-event-title {
        font-size: 0.75rem !important;
    }

    .daily-participants-badge {
        font-size: 0.6rem;
        padding: 1px 4px;
    }
}

/* Tippy Tooltip Styling */
.tippy-box[data-theme~='light'] {
    background-color: #ffffff;
    color: #1f2937;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
}

.tippy-box[data-theme~='light'][data-placement^='top'] > .tippy-arrow::before {
    border-top-color: #ffffff;
}

.tippy-content {
    padding: 10px 12px;
    font-size: 0.875rem;
    line-height: 1.45;
}

.tippy-content strong {
    font-weight: 600;
    color: #1e293b;
}

.calendar-event-tooltip {
    display: grid;
    gap: 4px;
    margin: 0;
    padding: 0;
    text-align: left;
}

.calendar-event-tooltip__title {
    margin: 0;
    font-size: 0.92rem;
    line-height: 1.4;
    font-weight: 700;
}

.calendar-event-tooltip__row {
    margin: 0;
    line-height: 1.4;
    font-size: 0.82rem;
}

.calendar-event-tooltip__row strong {
    margin-right: 4px;
}

.fc .calendar-range-between {
    background-color: #d1fae5 !important;
}

.fc .calendar-range-start,
.fc .calendar-range-end {
    background-color: #6ee7b7 !important;
}

.fc .fc-daygrid-day.calendar-range-between .fc-daygrid-day-frame,
.fc .fc-daygrid-day.calendar-range-between .fc-daygrid-day-number {
    background-color: #d1fae5 !important;
}

.fc .fc-daygrid-day.calendar-range-start .fc-daygrid-day-frame,
.fc .fc-daygrid-day.calendar-range-start .fc-daygrid-day-number,
.fc .fc-daygrid-day.calendar-range-end .fc-daygrid-day-frame,
.fc .fc-daygrid-day.calendar-range-end .fc-daygrid-day-number {
    background-color: #6ee7b7 !important;
}

.fc .fc-daygrid-day.requested-reservation-date .fc-daygrid-day-frame {
    background-color: #cffafe !important;
}

.fc .fc-daygrid-day.requested-reservation-date .fc-daygrid-day-number {
    background-color: #cffafe !important;
}

.fc .fc-daygrid-day.requested-reservation-date-start .fc-daygrid-day-frame,
.fc .fc-daygrid-day.requested-reservation-date-end .fc-daygrid-day-frame {
    background-color: #a5f3fc !important;
    box-shadow: inset 0 0 0 2px rgba(8, 145, 178, 0.55) !important;
}

.fc .fc-daygrid-day.requested-reservation-date-start .fc-daygrid-day-number,
.fc .fc-daygrid-day.requested-reservation-date-end .fc-daygrid-day-number {
    background-color: #a5f3fc !important;
}

.fc .requested-reservation-window {
    background-color: #22d3ee !important;
    border: 2px solid #0891b2 !important;
    border-radius: 10px !important;
    opacity: 0.32 !important;
}
.fc-timegrid .requested-reservation-window {
    margin-left: 4px;
    margin-right: 4px;
    box-shadow: 0 0 0 1px rgba(8, 145, 178, 0.18);
}

.fc .requested-schedule-card {
    z-index: 2;
    border: 1px solid #0891b2 !important;
    border-radius: 0.5rem !important;
    background: #ecfeff !important;
    color: #164e63 !important;
    box-shadow: 0 1px 3px rgba(8, 145, 178, 0.2) !important;
}

.fc .requested-schedule-card .fc-event-main,
.fc .requested-schedule-card .fc-event-main-frame {
    color: #164e63 !important;
}

.fc .requested-schedule-card .fc-event-compact {
    min-height: 100%;
}

.fc .requested-schedule-card .fc-event-label,
.fc .requested-schedule-card .fc-event-meta-line {
    color: #164e63 !important;
}

.fc .requested-reservation-match {
    border: 2px solid #0891b2 !important;
    border-radius: 0.5rem !important;
    background: #ecfeff !important;
    color: #164e63 !important;
    box-shadow: 0 0 0 2px rgba(8, 145, 178, 0.2), 0 2px 6px rgba(8, 145, 178, 0.2) !important;
}

.fc .requested-reservation-match .fc-event-main,
.fc .requested-reservation-match .fc-event-main-frame,
.fc .requested-reservation-match .fc-event-label,
.fc .requested-reservation-match .fc-event-meta-line {
    color: #164e63 !important;
}

/* ============================================
   GOOGLE CALENDAR-STYLE THEME
   Scoped to .gcal-shell #calendar so it wins over the older rules above.
   ============================================ */
.gcal-shell {
    --gcal-line: #dadce0;
    --gcal-text: #3c4043;
    --gcal-muted: #70757a;
    --gcal-blue: #1a73e8;
    --gcal-blue-dark: #1967d2;
    --gcal-blue-soft: #e8f0fe;
    --gcal-hover: #f1f3f4;
}
.gcal-shell {
    display: flex;
    flex-direction: column;
    overflow: hidden;
    border: 1px solid var(--gcal-line);
    border-radius: 1rem;
    background: #ffffff;
}
.gcal-sidebar { flex: none; padding: 1rem; border-bottom: 1px solid var(--gcal-line); }
.gcal-muted-text { color: #5f6368; }
.gcal-main { flex: 1 1 auto; min-width: 0; }
.gcal-legend-list { margin-top: 0.5rem; display: flex; flex-wrap: wrap; gap: 0.5rem 1.25rem; list-style: none; padding: 0; }
@media (min-width: 1024px) {
    .gcal-shell { flex-direction: row; }
    .gcal-sidebar { width: 16rem; border-bottom: none; border-right: 1px solid var(--gcal-line); }
    .gcal-legend-list { flex-direction: column; gap: 0.5rem; }
}
.gcal-side-heading { font-size: 0.8125rem; font-weight: 600; color: var(--gcal-text); }
.gcal-side-item { display: flex; align-items: center; gap: 0.625rem; font-size: 0.8125rem; color: var(--gcal-text); }
.gcal-swatch { width: 14px; height: 14px; border-radius: 3px; flex: none; background-color: var(--gcal-swatch); border: 2px solid var(--gcal-swatch); box-sizing: border-box; }
/* Legend filters: click to show or hide, like Google Calendar's calendar list. */
.gcal-filter { width: 100%; margin: -0.25rem -0.375rem; padding: 0.25rem 0.375rem; border: 0; border-radius: 0.5rem; background: transparent; text-align: left; cursor: pointer; }
.gcal-filter:hover { background: var(--gcal-hover); }
.gcal-filter:focus-visible { outline: 2px solid var(--gcal-blue); outline-offset: 1px; }
.gcal-filter[aria-pressed="false"] { color: var(--gcal-muted); }
.gcal-filter[aria-pressed="false"] > span:last-child { text-decoration: line-through; }
.gcal-filter[aria-pressed="false"] .gcal-swatch { background-color: transparent; }
.gcal-filter[aria-pressed="false"] .gcal-sample { opacity: 0.35; }
.gcal-filter-reset { border: 0; background: transparent; padding: 0; font-size: 0.75rem; font-weight: 600; color: var(--gcal-blue); cursor: pointer; }
.gcal-filter-reset:hover { text-decoration: underline; }
.gcal-legend-list:has(.gcal-filter) { flex-direction: column; flex-wrap: nowrap; gap: 2px; }
.gcal-legend-list:has(.gcal-filter) > li { width: 100%; }
.gcal-filter { margin: 0 -0.375rem; width: calc(100% + 0.75rem); }
/* All-day row chips: activity title first, then venue and status, cut with an ellipsis. */
.gcal-event--allday { display: flex; min-width: 0; overflow: hidden; }
.gcal-event--allday .gcal-title { flex: 0 1 auto; max-width: 100%; font-weight: 600; }
.gcal-event--allday .gcal-allday-meta { flex: 1 1 0; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; opacity: 0.9; }
.gcal-shell #calendar.fc .fc-timegrid-more-link { background: var(--gcal-hover); color: var(--gcal-text); font-size: 0.75rem; font-weight: 600; border-radius: 4px; padding: 2px 6px; box-shadow: 0 1px 2px rgba(0,0,0,.15); bottom: auto !important; height: auto; }
.gcal-sample { width: 22px; height: 12px; border-radius: 4px; flex: none; box-sizing: border-box; }
.gcal-sample--solid { background: var(--gcal-blue); }
.gcal-sample--tentative { background: var(--gcal-blue-soft); border: 1px solid var(--gcal-blue); }
.gcal-sample--declined { background: var(--gcal-hover); border: 1px solid var(--gcal-line); position: relative; }
.gcal-sample--declined::after { content: ''; position: absolute; left: 3px; right: 3px; top: 50%; border-top: 1px solid var(--gcal-muted); }
.gcal-sample--maintenance { background: repeating-linear-gradient(135deg, #f1f3f4 0 3px, #dadce0 3px 5px); border: 1px dashed #9aa0a6; }
.gcal-sample--requested { background: #ecfeff; border: 1px solid #0891b2; }
.gcal-sample--awaiting { background: #fffbeb; border: 1px dashed #d97706; }

/* Root, grid lines and toolbar */
.gcal-shell #calendar.fc {
    --fc-border-color: var(--gcal-line);
    --fc-today-bg-color: transparent;
    --fc-now-indicator-color: #ea4335;
    --fc-page-bg-color: #ffffff;
    color: var(--gcal-text);
}
.gcal-shell #calendar.fc .fc-scrollgrid,
.gcal-shell #calendar.fc td,
.gcal-shell #calendar.fc th { border-color: var(--gcal-line) !important; }
.gcal-shell #calendar.fc .fc-toolbar.fc-header-toolbar { margin-bottom: 0.75rem !important; gap: 0.5rem; flex-wrap: wrap; }
.gcal-shell #calendar.fc .fc-toolbar-chunk { display: flex; align-items: center; gap: 0.25rem; flex-wrap: wrap; }
.gcal-shell #calendar.fc .fc-toolbar-title { font-size: 1.375rem !important; font-weight: 400 !important; color: var(--gcal-text) !important; margin: 0 0 0 0.5rem !important; }
.gcal-shell #calendar.fc .fc-button {
    background: #ffffff !important;
    border: 1px solid var(--gcal-line) !important;
    color: var(--gcal-text) !important;
    box-shadow: none !important;
    text-transform: none !important;
    font-size: 0.875rem !important;
    font-weight: 500 !important;
    padding: 0.4rem 0.9rem !important;
    border-radius: 4px !important;
}
.gcal-shell #calendar.fc .fc-button:hover:not(:disabled) { background: var(--gcal-hover) !important; }
.gcal-shell #calendar.fc .fc-button:focus-visible { outline: 2px solid var(--gcal-blue) !important; outline-offset: 1px; }
.gcal-shell #calendar.fc .fc-button-group > .fc-button { border-radius: 0 !important; }
.gcal-shell #calendar.fc .fc-button-group > .fc-button:first-child { border-radius: 4px 0 0 4px !important; }
.gcal-shell #calendar.fc .fc-button-group > .fc-button:last-child { border-radius: 0 4px 4px 0 !important; }
.gcal-shell #calendar.fc .fc-button-group > .fc-button:not(:first-child) { margin-left: -1px !important; }
.gcal-shell #calendar.fc .fc-button-active { background: var(--gcal-blue-soft) !important; color: var(--gcal-blue-dark) !important; border-color: #d2e3fc !important; position: relative; z-index: 1; }
.gcal-shell #calendar.fc .fc-prev-button,
.gcal-shell #calendar.fc .fc-next-button {
    border: none !important;
    background: transparent !important;
    border-radius: 9999px !important;
    width: 2.25rem; height: 2.25rem;
    padding: 0 !important;
    margin: 0 !important;
    display: inline-flex; align-items: center; justify-content: center;
    color: #5f6368 !important;
}
.gcal-shell #calendar.fc .fc-prev-button:hover:not(:disabled),
.gcal-shell #calendar.fc .fc-next-button:hover:not(:disabled) { background: var(--gcal-hover) !important; }
.gcal-shell #calendar.fc .fc-today-button { margin-right: 0.5rem !important; }
.gcal-shell #calendar.fc .fc-button:disabled { opacity: 0.45 !important; }

/* Column headers */
.gcal-shell #calendar.fc .fc-col-header-cell { background: #ffffff !important; padding: 0.375rem 0 !important; font-weight: 500 !important; }
.gcal-shell #calendar.fc .fc-col-header-cell-cushion {
    display: flex; flex-direction: column; align-items: center; gap: 0.25rem;
    font-size: 11px !important; font-weight: 500 !important; letter-spacing: 0.06em;
    text-transform: uppercase; color: var(--gcal-muted) !important; text-decoration: none !important;
    padding: 2px 4px !important;
}
.gcal-dow { font-size: 11px; font-weight: 500; letter-spacing: 0.06em; text-transform: uppercase; color: var(--gcal-muted); }
.gcal-dom {
    display: inline-flex; align-items: center; justify-content: center;
    width: 2.5rem; height: 2.5rem; border-radius: 9999px;
    font-size: 1.5rem; font-weight: 400; letter-spacing: 0; color: var(--gcal-text);
}
.gcal-dom.is-today { background: var(--gcal-blue); color: #ffffff; }
.gcal-dow.is-today { color: var(--gcal-blue); }

/* Month grid cells */
.gcal-shell #calendar.fc .fc-daygrid-day,
.gcal-shell #calendar.fc .fc-daygrid-day:hover,
.gcal-shell #calendar.fc .fc-daygrid-day.fc-day-other,
.gcal-shell #calendar.fc .fc-daygrid-day.fc-day-weekend .fc-daygrid-day-frame,
.gcal-shell #calendar.fc .fc-daygrid-day.fc-today,
.gcal-shell #calendar.fc .fc-daygrid-day.fc-day-today { background-color: #ffffff !important; box-shadow: none !important; }
.gcal-shell #calendar.fc .fc-daygrid-day-top { flex-direction: row !important; justify-content: center; }
.gcal-shell #calendar.fc .fc-daygrid-day-number {
    width: 24px; height: 24px;
    margin: 4px auto 2px !important;
    padding: 0 !important;
    border: none !important;
    border-radius: 9999px !important;
    display: inline-flex !important; align-items: center !important; justify-content: center !important;
    font-size: 12px !important; font-weight: 500 !important;
    color: var(--gcal-text) !important;
    background: transparent !important;
    text-decoration: none !important;
}
.gcal-shell #calendar.fc .fc-day-other .fc-daygrid-day-number { color: #9aa0a6 !important; }
.gcal-shell #calendar.fc .fc-daygrid-day.fc-today .fc-daygrid-day-number,
.gcal-shell #calendar.fc .fc-daygrid-day.fc-day-today .fc-daygrid-day-number { background: var(--gcal-blue) !important; color: #ffffff !important; }
.gcal-shell #calendar.fc .day-status-icons { display: none !important; }
.gcal-shell #calendar.fc .daily-participants-badge { background: var(--gcal-hover) !important; color: #5f6368 !important; border: none !important; box-shadow: none !important; font-weight: 500 !important; }

/* Date-picker selection and requested dates (kept, in Google's blue / cyan) */
.gcal-shell #calendar.fc .fc-daygrid-day.calendar-range-between .fc-daygrid-day-frame,
.gcal-shell #calendar.fc .fc-daygrid-day.calendar-range-start .fc-daygrid-day-frame,
.gcal-shell #calendar.fc .fc-daygrid-day.calendar-range-end .fc-daygrid-day-frame { background-color: var(--gcal-blue-soft) !important; }
.gcal-shell #calendar.fc .fc-daygrid-day.calendar-range-start .fc-daygrid-day-number,
.gcal-shell #calendar.fc .fc-daygrid-day.calendar-range-end .fc-daygrid-day-number { background: var(--gcal-blue) !important; color: #ffffff !important; }
.gcal-shell #calendar.fc .fc-daygrid-day.requested-reservation-date .fc-daygrid-day-frame { background-color: #ecfeff !important; }
.gcal-shell #calendar.fc .fc-daygrid-day.requested-reservation-date-start .fc-daygrid-day-frame,
.gcal-shell #calendar.fc .fc-daygrid-day.requested-reservation-date-end .fc-daygrid-day-frame { background-color: #cffafe !important; box-shadow: inset 0 0 0 1px rgba(8, 145, 178, 0.5) !important; }
.gcal-shell #calendar.fc .fc-daygrid-day.requested-reservation-date-start .fc-daygrid-day-number,
.gcal-shell #calendar.fc .fc-daygrid-day.requested-reservation-date-end .fc-daygrid-day-number { background: #0891b2 !important; color: #ffffff !important; }

/* Time grid */
.gcal-shell #calendar.fc .fc-timegrid-slot { border-color: var(--gcal-line) !important; }
.gcal-shell #calendar.fc .fc-timegrid-slot-minor { border-top-style: none !important; }
.gcal-shell #calendar.fc .fc-timegrid-slot-label-cushion,
.gcal-shell #calendar.fc .fc-timegrid-axis-cushion { font-size: 10px !important; color: var(--gcal-muted) !important; font-weight: 400 !important; }
.gcal-shell #calendar.fc .fc-timegrid-slot-label { vertical-align: top !important; border-top-color: transparent !important; }
.gcal-shell #calendar.fc .fc-timegrid-slot-label-cushion { position: relative; top: -0.6em; background: #ffffff; padding-right: 8px !important; }
.gcal-shell #calendar.fc .fc-timegrid-col.fc-day-sat,
.gcal-shell #calendar.fc .fc-timegrid-col.fc-day-sun,
.gcal-shell #calendar.fc .fc-timegrid-col.fc-day-today { background: #ffffff !important; }
.gcal-shell #calendar.fc .fc-timegrid-now-indicator-line { border-width: 2px 0 0 !important; }
.gcal-shell #calendar.fc .fc-timegrid-now-indicator-arrow { border: none !important; width: 12px; height: 12px; border-radius: 9999px; background: var(--fc-now-indicator-color); margin-top: -6px !important; margin-left: -6px !important; }

/* Events: solid = approved, tinted outline = tentative, grey struck = rejected/cancelled */
.gcal-shell #calendar.fc .fc-event {
    --gcal-color: var(--gcal-blue);
    background: var(--gcal-color) !important;
    border: 1px solid var(--gcal-color) !important;
    border-radius: 4px !important;
    color: #ffffff !important;
    font-size: 12px !important;
    line-height: 1.3 !important;
    box-shadow: none !important;
    transform: none !important;
}
.gcal-shell #calendar.fc .fc-event .fc-event-main,
.gcal-shell #calendar.fc .fc-event .fc-event-main-frame { color: inherit !important; padding: 0 !important; }
.gcal-shell #calendar.fc .fc-event:hover { box-shadow: 0 1px 3px rgba(60, 64, 67, 0.3), 0 4px 8px 3px rgba(60, 64, 67, 0.15) !important; transform: none !important; }
.gcal-shell #calendar.fc .fc-event.gcal-tentative {
    background: #ffffff !important;
    background: color-mix(in srgb, var(--gcal-color) 12%, #ffffff) !important;
    color: var(--gcal-text) !important;
}
.gcal-shell #calendar.fc .fc-event.gcal-declined { background: var(--gcal-hover) !important; border-color: var(--gcal-line) !important; color: var(--gcal-muted) !important; }
.gcal-shell #calendar.fc .fc-event.gcal-declined .gcal-title { text-decoration: line-through; }
.gcal-shell #calendar.fc .fc-event.gcal-maintenance { background: repeating-linear-gradient(135deg, #f1f3f4 0 6px, #e8eaed 6px 10px) !important; border: 1px dashed #9aa0a6 !important; color: var(--gcal-text) !important; }
.gcal-shell #calendar.fc .fc-event.awaiting-venue-confirmation-event { background: #fffbeb !important; border: 1px dashed #d97706 !important; color: #78350f !important; }
.gcal-shell #calendar.fc .fc-timegrid-event { border-radius: 6px !important; box-shadow: 0 0 0 1px #ffffff !important; }
.gcal-shell #calendar.fc .fc-timegrid-event:hover { box-shadow: 0 0 0 1px #ffffff, 0 1px 3px rgba(60, 64, 67, 0.3), 0 4px 8px 3px rgba(60, 64, 67, 0.15) !important; }

/* Month view: timed events as a dot + time + title row, like Google's month grid */
.gcal-shell #calendar.fc .fc-daygrid-event.gcal-dotted { background: transparent !important; border-color: transparent !important; color: var(--gcal-text) !important; }
.gcal-shell #calendar.fc .fc-daygrid-event.gcal-dotted:hover { background: var(--gcal-hover) !important; box-shadow: none !important; }
.gcal-shell #calendar.fc .fc-daygrid-event.gcal-dotted.gcal-declined { color: var(--gcal-muted) !important; }
.gcal-shell #calendar.fc .fc-daygrid-event { margin: 1px 4px !important; }

.gcal-event { display: flex; min-width: 0; overflow: hidden; }
.gcal-event--chip { align-items: center; gap: 6px; padding: 1px 4px; white-space: nowrap; }
.gcal-event--bar { align-items: center; padding: 1px 6px; white-space: nowrap; font-weight: 500; }
.gcal-event--block { flex-direction: column; gap: 1px; height: 100%; padding: 2px 6px; }
.gcal-dot { width: 8px; height: 8px; border-radius: 9999px; flex: none; background: var(--gcal-color); border: 2px solid var(--gcal-color); box-sizing: border-box; }
.gcal-tentative .gcal-dot,
.awaiting-venue-confirmation-event .gcal-dot { background: #ffffff; }
.gcal-declined .gcal-dot { background: #bdc1c6; border-color: #bdc1c6; }
.gcal-maintenance .gcal-dot { background: #9aa0a6; border-color: #9aa0a6; }
.gcal-time { flex: none; color: inherit; opacity: 0.85; }
.gcal-event--chip .gcal-time { color: var(--gcal-muted); opacity: 1; }
.gcal-title { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; }
.gcal-event--block .gcal-title { white-space: normal; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
/* QA 11-21 #12: long one-line titles scroll so the whole name can be read. */
.gcal-title.is-scrolling { text-overflow: clip; }
.gcal-title .gcal-scroll-text { display: inline-block; white-space: nowrap; }
.gcal-title.is-scrolling .gcal-scroll-text {
    padding-right: 1.5rem;
    animation: event-label-marquee var(--event-marquee-duration, 9s) linear infinite alternate;
    will-change: transform;
}
.fc-event:hover .gcal-title.is-scrolling .gcal-scroll-text,
.fc-event:focus .gcal-title.is-scrolling .gcal-scroll-text,
.fc-event:focus-within .gcal-title.is-scrolling .gcal-scroll-text { animation-play-state: paused; }
@media (prefers-reduced-motion: reduce) {
    .gcal-title.is-scrolling { text-overflow: ellipsis; }
    .gcal-title.is-scrolling .gcal-scroll-text { animation: none; transform: none; display: inline; padding-right: 0; }
}
.gcal-meta { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 11px; opacity: 0.9; }
.gcal-status { font-style: italic; }

/* A.5: one-line label for bookings shorter than an hour */
.gcal-shell #calendar.fc .fc-timegrid-event .gcal-event--chip { height: 100%; align-items: center; padding: 0 6px; overflow: hidden; }
.gcal-shell #calendar.fc .fc-timegrid-event .gcal-time--short { color: inherit; opacity: 0.85; font-weight: 500; }

/* Requested schedule and the matching booking keep their cyan highlight */
.gcal-shell #calendar.fc .fc-event.requested-schedule-card { background: #ecfeff !important; border: 1px solid #0891b2 !important; color: #164e63 !important; }
.gcal-shell #calendar.fc .fc-event.requested-reservation-match {
    background: #ecfeff !important;
    border: 2px solid #0891b2 !important;
    color: #164e63 !important;
    box-shadow: 0 0 0 2px rgba(8, 145, 178, 0.25) !important;
}
.gcal-shell #calendar.fc .requested-schedule-card .gcal-dot,
.gcal-shell #calendar.fc .requested-reservation-match .gcal-dot { background: #0891b2; border-color: #0891b2; }

@media (max-width: 640px) {
    .gcal-shell #calendar.fc .fc-toolbar-title { font-size: 1.125rem !important; }
    .gcal-shell #calendar.fc .fc-button { padding: 0.35rem 0.6rem !important; font-size: 0.8125rem !important; }
    .gcal-dom { width: 2rem; height: 2rem; font-size: 1.125rem; }
}

</style>

<!-- FullCalendar JS & CSS -->
<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js"></script>

<!-- Tippy.js for Tooltips -->
<script src="https://unpkg.com/@popperjs/core@2"></script>
<script src="https://unpkg.com/tippy.js@6"></script>
<link rel="stylesheet" href="https://unpkg.com/tippy.js@6/themes/light.css">

<script>
document.addEventListener('DOMContentLoaded', function() {
    var calendarEl = document.getElementById('calendar');
    var currentRole = '{{ $role }}';
    var isPublicCalendar = @json(!auth()->check());
    var calendarParams = new URLSearchParams(window.location.search);
    var isDateSelectionMode = @json($dateSelectionMode);
    var requestedStartDate = calendarParams.get('start_date') || '';
    var requestedEndDate = calendarParams.get('end_date') || requestedStartDate;
    var requestedStartTime = calendarParams.get('start_time') || '';
    var requestedEndTime = calendarParams.get('end_time') || '';
    var requestedRequestId = calendarParams.get('request_id') || '';
    function requestedTimeToMinutes(value) {
        var parts = String(value || '').split(':').map(Number);
        if (parts.length < 2 || parts[0] > 23 || parts[1] > 59) return null;
        return (parts[0] * 60) + parts[1];
    }
    var hasRequestedDateRange = /^\d{4}-\d{2}-\d{2}$/.test(requestedStartDate)
        && /^\d{4}-\d{2}-\d{2}$/.test(requestedEndDate)
        && requestedEndDate >= requestedStartDate;
    var hasRequestedTimeValues = /^\d{2}:\d{2}(?::\d{2})?$/.test(requestedStartTime)
        && /^\d{2}:\d{2}(?::\d{2})?$/.test(requestedEndTime);
    var hasValidRequestedDailyTimeRange = hasRequestedTimeValues
        && requestedTimeToMinutes(requestedStartTime) !== null
        && requestedTimeToMinutes(requestedEndTime) !== null
        && requestedTimeToMinutes(requestedEndTime) > requestedTimeToMinutes(requestedStartTime);
    var hasRequestedTimeRange = hasValidRequestedDailyTimeRange;
    var requestedScheduleHighlightSent = false;
    var selectionStartDate = null;
    var selectionEndDate = null;
    function calendarDateKey(date) {
        var year = date.getFullYear();
        var month = String(date.getMonth() + 1).padStart(2, '0');
        var day = String(date.getDate()).padStart(2, '0');
        return year + '-' + month + '-' + day;
    }
    function formatRequestedDate(dateValue) {
        var parts = dateValue.split('-');
        return new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2])).toLocaleDateString('en-US', {
            month: 'short',
            day: 'numeric',
            year: 'numeric'
        });
    }
    function formatRequestedTime(timeValue) {
        var parts = String(timeValue || '00:00').split(':');
        var hours = Number(parts[0] || 0);
        var minutes = Number(parts[1] || 0);
        var meridiem = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12 || 12;
        return hours + ':' + String(minutes).padStart(2, '0') + ' ' + meridiem;
    }
    if (hasRequestedDateRange) {
        var requestedScheduleNotice = document.getElementById('requested-calendar-highlight');
        if (requestedScheduleNotice) {
            var dateLabel = formatRequestedDate(requestedStartDate);
            if (requestedEndDate !== requestedStartDate) {
                dateLabel += ' – ' + formatRequestedDate(requestedEndDate);
            }
            var timeLabel = hasRequestedTimeRange
                ? ' · ' + formatRequestedTime(requestedStartTime) + '–' + formatRequestedTime(requestedEndTime)
                : '';
            requestedScheduleNotice.textContent = 'Requested schedule: ' + dateLabel + timeLabel;
            requestedScheduleNotice.classList.remove('hidden');
        }
    }
    function renderSelectedDateRange() {
        if (!isDateSelectionMode || !calendarEl) return;
        var dayCells = calendarEl.querySelectorAll('[data-date]');
        dayCells.forEach(function(cell) {
            cell.classList.remove('calendar-range-start', 'calendar-range-between', 'calendar-range-end');
            var cellDate = cell.dataset.date;
            if (!selectionStartDate || !cellDate) return;
            if (cellDate === selectionStartDate) cell.classList.add('calendar-range-start');
            if (selectionEndDate && cellDate === selectionEndDate) cell.classList.add('calendar-range-end');
            if (selectionEndDate && cellDate > selectionStartDate && cellDate < selectionEndDate) {
                cell.classList.add('calendar-range-between');
            }
        });
    }

    // Legend filters. A hidden venue or status is left out of the events handed to
    // the calendar; the choice is remembered in this browser only.
    var LEGEND_FILTER_STORAGE_KEY = 'pitfr.calendar.hiddenLegend';

    function hiddenLegendKeys() {
        var hidden = { venue: [], status: [] };
        document.querySelectorAll('.gcal-filter[aria-pressed="false"]').forEach(function (button) {
            var group = button.getAttribute('data-filter-group');
            if (hidden[group]) hidden[group].push(button.getAttribute('data-filter-key'));
        });
        return hidden;
    }

    function legendVenueKey(venueName) {
        var normalized = normalizeVenueName(venueName);
        if (normalized.includes('chic') || normalized.includes('conference hall')) return 'chic';
        if (normalized.includes('balay alumni')) return 'balay';
        if (normalized.includes('gym')) return 'gym';
        if (normalized.includes('oval') || normalized.includes('court')) return 'courts';
        return 'other';
    }

    function legendStatusKey(segment) {
        var id = String(segment.id || '');
        var classes = Array.isArray(segment.classNames) ? segment.classNames : [];
        if (id.indexOf('requested-reservation-window') === 0 || id.indexOf('requested-schedule-card') === 0) return 'requested';
        if (classes.indexOf('awaiting-venue-confirmation-event') !== -1) return 'awaiting';
        if (classes.indexOf('gcal-solid') !== -1) return 'approved';
        if (classes.indexOf('gcal-declined') !== -1) return 'declined';
        if (classes.indexOf('gcal-maintenance') !== -1) return 'maintenance';
        if (classes.indexOf('gcal-tentative') !== -1) return 'pending';
        return 'other';
    }

    function passesLegendFilter(segment) {
        var hidden = hiddenLegendKeys();
        if (!hidden.venue.length && !hidden.status.length) return true;
        var statusKey = legendStatusKey(segment);
        if (hidden.status.indexOf(statusKey) !== -1) return false;
        if (statusKey === 'requested' || !hidden.venue.length) return true;
        // A booking for several venues stays visible while any of them is shown.
        var venueText = String((segment.extendedProps && segment.extendedProps.venue) || '');
        var venueKeys = venueText.split(/,|;|\n/).map(legendVenueKey);
        if (!venueKeys.length) venueKeys = ['other'];
        return venueKeys.some(function (key) { return key === 'other' || hidden.venue.indexOf(key) === -1; });
    }

    function setupLegendFilters(calendar) {
        var buttons = Array.prototype.slice.call(document.querySelectorAll('.gcal-filter'));
        if (!buttons.length) return;
        var resetButton = document.querySelector('[data-filter-reset]');
        var saved = null;
        try { saved = JSON.parse(window.localStorage.getItem(LEGEND_FILTER_STORAGE_KEY) || 'null'); } catch (error) { saved = null; }
        if (saved && typeof saved === 'object') {
            buttons.forEach(function (button) {
                var list = saved[button.getAttribute('data-filter-group')];
                if (Array.isArray(list) && list.indexOf(button.getAttribute('data-filter-key')) !== -1) {
                    button.setAttribute('aria-pressed', 'false');
                }
            });
        }
        var syncReset = function () {
            var anyHidden = buttons.some(function (button) { return button.getAttribute('aria-pressed') === 'false'; });
            if (resetButton) resetButton.classList.toggle('hidden', !anyHidden);
        };
        var apply = function () {
            syncReset();
            try { window.localStorage.setItem(LEGEND_FILTER_STORAGE_KEY, JSON.stringify(hiddenLegendKeys())); } catch (error) {}
            calendar.refetchEvents();
        };
        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                button.setAttribute('aria-pressed', button.getAttribute('aria-pressed') === 'false' ? 'true' : 'false');
                apply();
            });
        });
        if (resetButton) {
            resetButton.addEventListener('click', function () {
                buttons.forEach(function (button) { button.setAttribute('aria-pressed', 'true'); });
                apply();
            });
        }
        syncReset();
    }

    function normalizeVenueName(value) {
        return String(value || '').toLowerCase().trim();
    }

            function getVenueClass(venueName) {
                var normalized = normalizeVenueName(venueName);
                if (normalized.includes('chic') || normalized.includes('conference hall')) return 'venue-chic';
                if (normalized.includes('balay alumni')) return 'venue-balay';
                if (normalized.includes('oval')) return 'venue-oval';
                if (normalized.includes('gym')) return 'venue-gymnasium';
                if (normalized.includes('covered court')) return 'venue-covered-court';
                if (normalized.includes('volleyball court')) return 'venue-volleyball';
                return 'venue-other';
            }

    function normalizeStatusLabel(statusValue) {
                var normalized = String(statusValue || '').trim();
                if (!normalized) return '';
                var lower = normalized.toLowerCase();
                var labelMap = {
                    approved: 'Approved',
                    pending: 'Pending',
                'awaiting facility confirmation': 'Awaiting facility confirmation',
                rejected: 'Rejected',
                    cancelled: 'Cancelled',
                    completed: 'Completed',
                    needs_reschedule: 'Needs Reschedule',
                    conflict: 'Conflict',
                    urgent: 'Urgent',
                    'under review': 'Under Review'
                };
                return labelMap[lower] || normalized.replace(/_/g, ' ').replace(/\b\w/g, function(letter) {
                    return letter.toUpperCase();
                });
            }

            function getStatusBadgeTone(statusValue) {
                var normalized = String(statusValue || '').trim().toLowerCase();
                if (normalized === 'cancelled') {
                    return 'status-neutral';
                }
                if (normalized === 'approved') {
                    return 'status-approved';
                }
                if (normalized === 'pending') {
                    return 'status-pending';
                }
                if (normalized === 'awaiting facility confirmation' || normalized === 'awaiting venue confirmation') {
                    return 'status-awaiting-venue-confirmation';
                }
                if (['rejected', 'conflict', 'urgent'].includes(normalized)) {
                    return 'status-rejected';
                }
                if (normalized === 'needs_reschedule') {
                    return 'status-needs-reschedule';
                }
                if (normalized === 'completed') {
                    return 'status-completed';
                }
                return 'status-neutral';
            }

            function getStatusColorInfo(statusValue) {
                var normalized = String(statusValue || '').toLowerCase();
                var textColor = '#111827';
                if (normalized === 'cancelled') {
                    return { bg: '#e2e8f0', border: '#94a3b8', text: '#475569' };
                }
                if (normalized === 'approved') {
                    return { bg: '#10b981', border: '#059669', text: textColor };
                }
                if (normalized === 'pending') {
                    return { bg: '#f59e0b', border: '#d97706', text: textColor };
                }
                if (['rejected', 'conflict', 'urgent'].includes(normalized)) {
                    return { bg: '#dc2626', border: '#b91c1c', text: textColor };
                }
                if (normalized === 'needs_reschedule') {
                    return { bg: '#f97316', border: '#ea580c', text: textColor };
                }
                if (normalized === 'completed') {
                    return { bg: '#64748b', border: '#475569', text: textColor };
                }
                return { bg: '#e5e7eb', border: '#cbd5e1', text: textColor };
            }

    if (!calendarEl) {
        console.error('Calendar element not found!');
        var errorDiv = document.createElement('div');
        errorDiv.className = 'p-4 bg-red-50 border border-red-200 rounded-lg text-red-800';
        var strong = document.createElement('strong');
        strong.textContent = 'Error:';
        errorDiv.appendChild(strong);
        errorDiv.appendChild(document.createTextNode(' Calendar could not be loaded. Please refresh the page.'));
        document.querySelector('.bg-white.rounded-lg.shadow-md.p-6').appendChild(errorDiv);
        return;
    }
    
    try {
        function getInitialCalendarView() {
            if (isDateSelectionMode) {
                return 'dayGridMonth';
            }
            if (window.innerWidth < 640) {
                return 'timeGridDay';
            }
            if (window.innerWidth < 1024) {
                return 'timeGridWeek';
            }
            return 'dayGridMonth';
        }

        function getRequestedScheduleInitialView() {
            if (!hasRequestedDateRange || !hasRequestedTimeRange) return getInitialCalendarView();

            var startParts = requestedStartDate.split('-').map(Number);
            var endParts = requestedEndDate.split('-').map(Number);
            var startUtc = Date.UTC(startParts[0], startParts[1] - 1, startParts[2]);
            var endUtc = Date.UTC(endParts[0], endParts[1] - 1, endParts[2]);
            var days = Math.round((endUtc - startUtc) / 86400000);

            return days === 0 ? 'timeGridDay' : (days <= 6 ? 'timeGridWeek' : getInitialCalendarView());
        }

        // Derive today's date in Philippine Time, never in the browser's timezone.
        var philippineTodayParts = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit'
        }).formatToParts(new Date());
        var philippineTodayPart = function(type) {
            var part = philippineTodayParts.find(function(item) { return item.type === type; });
            return part ? part.value : '';
        };
        var localToday = philippineTodayPart('year') + '-' + philippineTodayPart('month') + '-' + philippineTodayPart('day');

        // Track current view for use in event callbacks
        var currentViewType = getInitialCalendarView();

        function refreshEventMarquees(root) {
            if (!root) return;

            var eventElements = root.matches && root.matches('.fc-event')
                ? [root]
                : Array.from(root.querySelectorAll('.fc-event'));

            window.requestAnimationFrame(function() {
                window.requestAnimationFrame(function() {
                    eventElements.forEach(function(eventElement) {
                        var activityViewport = eventElement.querySelector('.activity-marquee-viewport');
                        var activityName = eventElement.querySelector('.activity-name');
                        if (activityViewport && activityName) {
                            var activityOverflow = activityName.scrollWidth - activityViewport.clientWidth;
                            activityName.classList.toggle('is-overflowing', activityOverflow > 16);
                            if (activityOverflow > 16) {
                                activityName.style.setProperty('--event-scroll-distance', '-' + activityOverflow + 'px');
                                activityName.style.setProperty('--event-marquee-duration', Math.max(5, Math.min(14, 4 + (activityOverflow / 24))) + 's');
                            } else {
                                activityName.style.removeProperty('--event-scroll-distance');
                                activityName.style.removeProperty('--event-marquee-duration');
                            }
                        }

                        eventElement.querySelectorAll('.gcal-title').forEach(function(titleEl) {
                            if (titleEl.closest('.gcal-event--block')) return;
                            var text = titleEl.querySelector('.gcal-scroll-text');
                            if (!text) {
                                text = document.createElement('span');
                                text.className = 'gcal-scroll-text';
                                while (titleEl.firstChild) text.appendChild(titleEl.firstChild);
                                titleEl.appendChild(text);
                            }
                            titleEl.classList.remove('is-scrolling');
                            var overflow = text.scrollWidth - titleEl.clientWidth;
                            if (titleEl.clientWidth > 0 && overflow > 4) {
                                titleEl.classList.add('is-scrolling');
                                text.style.setProperty('--event-scroll-distance', '-' + (overflow + 24) + 'px');
                                text.style.setProperty('--event-marquee-duration', Math.max(4, Math.min(16, 3 + (overflow / 20))) + 's');
                            } else {
                                text.style.removeProperty('--event-scroll-distance');
                                text.style.removeProperty('--event-marquee-duration');
                            }
                        });

                        eventElement.querySelectorAll('.venue-marquee-viewport').forEach(function(viewport) {
                            var venueName = viewport.querySelector('.venue-name');
                            if (!venueName) return;
                            var venueOverflow = venueName.scrollWidth - viewport.clientWidth;
                            venueName.classList.toggle('is-overflowing', venueOverflow > 16);
                            if (venueOverflow > 16) {
                                venueName.style.setProperty('--event-scroll-distance', '-' + venueOverflow + 'px');
                                venueName.style.setProperty('--event-marquee-duration', Math.max(6, Math.min(18, 5 + (venueOverflow / 18))) + 's');
                            } else {
                                venueName.style.removeProperty('--event-scroll-distance');
                                venueName.style.removeProperty('--event-marquee-duration');
                            }
                        });
                    });
                });
            });
        }

        if (window.ResizeObserver) {
            new ResizeObserver(function() {
                refreshEventMarquees(calendarEl);
            }).observe(calendarEl);
        } else {
            window.addEventListener('resize', function() {
                refreshEventMarquees(calendarEl);
            });
        }

        // FIX-06: calendar events requests - same-origin, one at a time, debounced while
        // navigating, cached per range, one retry for network failures only (never for
        // 403/5xx). Aborted or superseded requests never show errors or overwrite data.
        var pitfrCalendarFeed = (function () {
            var cache = {};
            var timer = null;
            var controller = null;
            var pendingReject = null;
            function abortError() {
                var error = new Error('Superseded calendar request');
                error.name = 'AbortError';
                return error;
            }
            function fetchOnce(url, signal) {
                return fetch(url, {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: signal
                }).then(async function (response) {
                    var contentType = (response.headers.get('content-type') || '').toLowerCase();
                    if (!response.ok) {
                        var body = await response.text();
                        var httpError = new Error('Calendar events request failed: HTTP ' + response.status);
                        httpError.status = response.status;
                        httpError.details = body.slice(0, 300);
                        throw httpError;
                    }
                    if (!contentType.includes('application/json')) {
                        var html = await response.text();
                        var typeError = new Error('Calendar endpoint returned a non-JSON response.');
                        typeError.status = response.status;
                        typeError.details = html.slice(0, 300);
                        throw typeError;
                    }
                    return response.json();
                });
            }
            function load(url, key) {
                if (cache[key]) return Promise.resolve(cache[key]);
                clearTimeout(timer);
                if (controller) controller.abort();
                if (pendingReject) pendingReject(abortError());
                return new Promise(function (resolve, reject) {
                    pendingReject = reject;
                    timer = setTimeout(function () {
                        pendingReject = null;
                        var mine = new AbortController();
                        controller = mine;
                        var attempt = function (tries) {
                            return fetchOnce(url, mine.signal).catch(function (error) {
                                var isNetworkFailure = error && error.name !== 'AbortError' && !error.status;
                                if (isNetworkFailure && tries === 0 && !mine.signal.aborted) {
                                    return new Promise(function (wait) { setTimeout(wait, 1200); }).then(function () { return attempt(1); });
                                }
                                throw error;
                            });
                        };
                        attempt(0).then(function (data) {
                            if (controller !== mine) throw abortError(); // a newer request replaced it
                            cache[key] = data;
                            resolve(data);
                        }).catch(reject);
                    }, 350);
                });
            }
            function showError(error, calendarElement) {
                console.error('Calendar events could not be loaded.', { status: error && error.status, message: error && error.message, details: error && error.details });
                document.querySelectorAll('[data-calendar-load-error]').forEach(function (node) { node.remove(); });
                if (!calendarElement || !calendarElement.parentNode) return;
                var box = document.createElement('div');
                box.setAttribute('data-calendar-load-error', '');
                box.setAttribute('role', 'alert');
                box.className = 'mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900';
                var text = document.createElement('p');
                text.textContent = error && error.status === 403
                    ? 'The calendar is temporarily unavailable because the server blocked the request. Please try again later.'
                    : 'The calendar events could not be loaded. Please check your connection and try again.';
                var retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'rounded-lg bg-amber-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-amber-700';
                retry.textContent = 'Retry';
                retry.addEventListener('click', function () {
                    box.remove();
                    cache = {};
                    if (window.calendar) window.calendar.refetchEvents();
                });
                box.appendChild(text);
                box.appendChild(retry);
                calendarElement.parentNode.insertBefore(box, calendarElement);
            }
            return { load: load, showError: showError };
        })();

        var calendar = new FullCalendar.Calendar(calendarEl, {
            initialView: getRequestedScheduleInitialView(),
            validRange: isDateSelectionMode ? { start: localToday } : undefined,
            initialDate: (() => {
                const date = requestedStartDate || calendarParams.get('date');
                return date && /^\d{4}-\d{2}-\d{2}$/.test(date) ? date : undefined;
            })(),
            nextDayThreshold: '00:00:00',
            displayEventEnd: true,
            // Let FullCalendar calculate slot height from the visible grid.
            contentHeight: 'auto',
            timeZone: 'Asia/Manila',
            // REQ-17: without a time zone plugin FullCalendar takes "now" from the device
            // clock, so a device set to another zone showed the wrong "today" and the
            // current-time line hours off. Give it the current Philippine wall-clock time.
            now: function() {
                var parts = new Intl.DateTimeFormat('en-CA', {
                    timeZone: 'Asia/Manila',
                    year: 'numeric', month: '2-digit', day: '2-digit',
                    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
                }).formatToParts(new Date()).reduce(function(values, part) {
                    values[part.type] = part.value;
                    return values;
                }, {});
                return parts.year + '-' + parts.month + '-' + parts.day + 'T' + parts.hour + ':' + parts.minute + ':' + parts.second;
            },
            locale: 'en',
            eventDisplay: 'block',
            slotEventOverlap: false, // overlapping bookings sit side by side
            eventMinHeight: 22, // short bookings stay readable
            dayMaxEvents: false, // Show all events, don't limit
            dayMaxEventRows: false, // Don't cap rows for daygrid
            // Google Calendar-style toolbar: Today, arrows and the title on the left, views on the right.
            headerToolbar: isDateSelectionMode ? {
                left: 'today prev,next title',
                center: '',
                right: hasRequestedDateRange ? 'dayGridMonth,timeGridWeek,timeGridDay' : ''
            } : {
                left: 'today prev,next title',
                center: '',
                right: 'dayGridMonth,timeGridWeek,timeGridDay'
            },
            buttonText: { today: 'Today', month: 'Month', week: 'Week', day: 'Day' },
            nowIndicator: true,
            views: {
                dayGridMonth: { dayHeaderFormat: { weekday: 'short' } },
                // Keep overlapping bookings readable: at most 2 side by side in the grid and
                // 3 rows in the all-day row; the rest open from a "+N more" link.
                timeGrid: { eventMaxStack: 2, dayMaxEventRows: 3 }
            },
            moreLinkClick: 'popover',
            moreLinkContent: function(arg) { return '+' + arg.num + ' more'; },
            dayHeaderContent: function(arg) {
                if (String(arg.view.type || '').indexOf('timeGrid') !== 0 || !window.calendar) return arg.text;
                var weekday = window.calendar.formatDate(arg.date, { weekday: 'short' });
                var dayOfMonth = window.calendar.formatDate(arg.date, { day: 'numeric' });
                var todayClass = arg.isToday ? ' is-today' : '';
                return { html: '<span class="gcal-dow' + todayClass + '">' + weekday + '</span><span class="gcal-dom' + todayClass + '">' + dayOfMonth + '</span>' };
            },
            eventClassNames: function(arg) {
                var props = arg.event.extendedProps || {};
                var isMonthGrid = String(arg.view.type || '').indexOf('dayGrid') === 0;
                if (!isMonthGrid || arg.event.display === 'background' || arg.event.allDay || props.scheduleType === 'whole_day') return [];
                if (props.isRequestedSchedule || arg.event.classNames.includes('requested-reservation-match')) return [];
                return ['gcal-dotted'];
            },
            slotLabelFormat: {
                meridiem: 'short',
                hour: 'numeric',
                omitZeroMinute: true
            },
            eventTimeFormat: {
                meridiem: 'short',
                hour: 'numeric',
                minute: '2-digit'
            },
            slotDuration: '01:00:00',
            slotLabelInterval: '01:00:00',
            snapDuration: '00:30:00',
            // Visible time range only. This must not alter the actual reservation start/end time.
            slotMinTime: '08:00',
            slotMaxTime: '24:00',
            // Keep whole-day reservations visible while preserving timed ranges.
            allDaySlot: true,
            windowResizeDelay: 100,
            windowResize: function() {
                if (isDateSelectionMode) return;
                var nextView = getInitialCalendarView();
                if (calendar.view.type !== nextView) {
                    calendar.changeView(nextView);
                }
            },
            viewDidMount: function(info) {
                // Update the current view type whenever the view changes
                currentViewType = info.view.type;
                
                // Refetch events with new view type to trigger transformation
                setTimeout(function() {
                    calendar.refetchEvents();
                }, 100);
            },
            datesSet: function() {
                refreshEventMarquees(calendarEl);
                renderSelectedDateRange();
            },
            eventsSet: function(events) {
                if (requestedScheduleHighlightSent || !hasRequestedDateRange || !hasRequestedTimeRange) return;
                if (!events.some(function(event) {
                    return String(event.id).startsWith('requested-reservation-window');
                })) return;

                requestedScheduleHighlightSent = true;
                if (window.parent !== window) {
                    window.parent.postMessage({
                        type: 'pitfr-requested-schedule-highlighted',
                        venue: calendarParams.get('venue') || '',
                        startDate: requestedStartDate,
                        endDate: requestedEndDate
                    }, window.location.origin);
                }
            },
            dayCellClassNames: function(info) {
                var classes = [];
                var isTimeGridView = currentViewType === 'timeGridWeek' || currentViewType === 'timeGridDay';
                if (info.date.getDay() === 0 || info.date.getDay() === 6) {
                    classes.push('fc-day-weekend');
                }
                if (isDateSelectionMode && selectionStartDate) {
                    var cellDate = calendarDateKey(info.date);
                    if (cellDate === selectionStartDate) classes.push('calendar-range-start');
                    if (selectionEndDate && cellDate === selectionEndDate) classes.push('calendar-range-end');
                    if (selectionEndDate && cellDate > selectionStartDate && cellDate < selectionEndDate) {
                        classes.push('calendar-range-between');
                    }
                }
                if (hasRequestedDateRange && !isTimeGridView) {
                    var requestedDate = calendarDateKey(info.date);
                    if (requestedDate >= requestedStartDate && requestedDate <= requestedEndDate) {
                        classes.push('requested-reservation-date');
                    }
                    if (requestedDate === requestedStartDate) classes.push('requested-reservation-date-start');
                    if (requestedDate === requestedEndDate) classes.push('requested-reservation-date-end');
                }
                return classes;
            },
            events: function(fetchInfo, successCallback, failureCallback) {
                // Detect view type from fetch range: month view fetches longer ranges
                var startDate = new Date(fetchInfo.startStr);
                var endDate = new Date(fetchInfo.endStr);
                var daysDiff = (endDate - startDate) / (1000 * 60 * 60 * 24);
                
                // Heuristic: if range > 20 days, it's likely a month view; if ~7 days, it's week view
                var viewType = currentViewType;
                if (daysDiff > 20) {
                    viewType = 'dayGridMonth';
                } else if (daysDiff > 6 && daysDiff <= 20) {
                    viewType = 'timeGridWeek';
                }
                
                console.log('📅 Events:', viewType, '|', Math.round(daysDiff), 'days');

                var eventsUrl = new URL('{{ route("calendar.events") }}', window.location.origin);
                var cancelledToggle = document.getElementById('include-cancelled-events');
                if (cancelledToggle && cancelledToggle.checked) {
                    eventsUrl.searchParams.set('include_cancelled', '1');
                }
                var requestedVenue = new URLSearchParams(window.location.search).get('venue');
                if (requestedVenue) {
                    eventsUrl.searchParams.set('venue', requestedVenue);
                }

                pitfrCalendarFeed.load(eventsUrl.toString(), eventsUrl.toString() + '|' + fetchInfo.startStr + '|' + fetchInfo.endStr)
                    .then(function(data) {
                        document.querySelectorAll('[data-calendar-load-error]').forEach(function (node) { node.remove(); });
                        console.log('✅ Calendar events loaded successfully:', data);
                        
                        // Store all events globally for dayCell rendering
                        window.allEventsData = data;
                        // REQ-07: a card is highlighted only when it is this request's booking
                        // for the selected venue and its own dates and times equal the selected slot.
                        var requestedVenueName = String(calendarParams.get('venue') || '').trim().toLowerCase();
                        function eventMatchesRequestedSlot(event) {
                            if (!requestedRequestId || !hasRequestedDateRange || !hasRequestedTimeRange) return false;
                            var eventProps = event.extendedProps || {};
                            if (String(eventProps.facilityRequestId || '') !== requestedRequestId) return false;

                            var eventVenues = (eventProps.eventVenue ? [eventProps.eventVenue] : String(event.venue || eventProps.venue || '').split(','))
                                .map(function(name) { return String(name).trim().toLowerCase(); })
                                .filter(Boolean);
                            if (requestedVenueName && eventVenues.length && eventVenues.indexOf(requestedVenueName) === -1) return false;

                            var eventStart = String(event.start_datetime || event.start || '').replace(' ', 'T');
                            var eventEnd = String(event.end_datetime || event.end || '').replace(' ', 'T');
                            return eventStart.slice(0, 10) === requestedStartDate
                                && eventEnd.slice(0, 10) === requestedEndDate
                                && eventStart.slice(11, 16) === requestedStartTime.slice(0, 5)
                                && eventEnd.slice(11, 16) === requestedEndTime.slice(0, 5);
                        }
                        var hasMatchingRequestedReservation = data.some(eventMatchesRequestedSlot);

                        // Helper function to create tooltip content
                        function createTooltipContent(event, status) {
                            function __esc(s) { var d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML; }
                            function formatDate(dateTime) {
                                if (!dateTime) return '';
                                var parts = String(dateTime).substring(0, 10).split('-');
                                if (parts.length !== 3) return '';
                                var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
                                return isNaN(date.getTime()) ? '' : date.toLocaleDateString('en-US', {
                                    month: 'long',
                                    day: 'numeric',
                                    year: 'numeric'
                                });
                            }
                            function formatTime(dateTime) {
                                if (!dateTime) return '';
                                var time = String(dateTime).substring(11, 16).split(':');
                                if (time.length !== 2) return '';
                                var hours = Number(time[0]);
                                var minutes = Number(time[1]);
                                if (!Number.isInteger(hours) || !Number.isInteger(minutes)) return '';
                                var meridiem = hours >= 12 ? 'PM' : 'AM';
                                return (hours % 12 || 12) + ':' + String(minutes).padStart(2, '0') + ' ' + meridiem;
                            }
                            var tooltipContent = '<div class="calendar-event-tooltip">';
                            var displayTitle = event.extendedProps && event.extendedProps.purpose ? event.extendedProps.purpose : (event.title || 'Facility Request');
                            var displayStatus = event.extendedProps && event.extendedProps.displayStatus;
                            var statusText = displayStatus ? __esc(displayStatus) : (status ? __esc(status) : 'Pending');
                            var canonicalStart = event.start_datetime || event.start || '';
                            var canonicalEnd = event.end_datetime || event.end || '';
                            var startDate = formatDate(canonicalStart);
                            var endDate = formatDate(canonicalEnd);
                            var dateText = startDate && endDate && startDate !== endDate ? startDate + ' – ' + endDate : (startDate || endDate);
                            var startTime = formatTime(canonicalStart);
                            var endTime = formatTime(canonicalEnd);
                            var timeText = startTime && endTime ? startTime + ' – ' + endTime : (startTime || endTime);
                            var venue = event.venue || (event.extendedProps && event.extendedProps.venue) || '';
                            var venueText = venue ? __esc(venue) : '';

                            tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Activity:</strong> ' + __esc(displayTitle) + '</div>';
                            if (!isPublicCalendar) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Status:</strong> ' + statusText + '</div>';
                            }
                            if (dateText) tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Date:</strong> ' + __esc(dateText) + '</div>';
                            if (timeText) tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Time:</strong> ' + __esc(timeText) + '</div>';
                            if (venueText) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Facility:</strong> ' + venueText + '</div>';
                            }
                            if (event.extendedProps && event.extendedProps.equipment && event.extendedProps.equipment.length) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Equipment:</strong> ' + __esc(event.extendedProps.equipment.join(', ')) + '</div>';
                            }
                            if (event.extendedProps && event.extendedProps.controlNumber) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Control No.:</strong> ' + __esc(event.extendedProps.controlNumber) + '</div>';
                            }
                            if (statusText && ['Rejected', 'Needs Reschedule', 'Conflict'].includes(statusText)) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Conflict:</strong> Review availability restrictions before choosing an alternative schedule.</div>';
                            }

                            if (!isPublicCalendar && event.extendedProps && event.extendedProps.requestor) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Requestor:</strong> ' + __esc(event.extendedProps.requestor) + '</div>';
                            }
                            if (!isPublicCalendar && event.extendedProps && event.extendedProps.assistedBy) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Assisted by:</strong> ' + __esc(event.extendedProps.assistedBy) + '</div>';
                            }
                            if (!isPublicCalendar && event.extendedProps && event.extendedProps.priority) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Priority:</strong> ' + __esc(event.extendedProps.priority) + '</div>';
                            }
                            if (!isPublicCalendar && event.extendedProps && event.extendedProps.isUrgent) {
                                tooltipContent += '<div class="calendar-event-tooltip__row"><strong>Urgent:</strong> Yes</div>';
                            }
                            tooltipContent += '</div>';
                            return tooltipContent;
                        }

                        // Google-style look per status: solid (approved), tinted outline (tentative),
                        // grey struck-through (rejected/cancelled), striped (maintenance).
                        function gcalTone(statusValue, awaiting) {
                            var normalized = String(statusValue || '').toLowerCase().replace(/[_\s]+/g, ' ').trim();
                            if (awaiting) return 'gcal-tentative';
                            if (['approved', 'completed', 'confirmed'].includes(normalized)) return 'gcal-solid';
                            if (['rejected', 'cancelled', 'canceled', 'conflict'].includes(normalized)) return 'gcal-declined';
                            if (['maintenance', 'closure', 'closed'].includes(normalized)) return 'gcal-maintenance';
                            return 'gcal-tentative';
                        }

                        // Helper function to create a single FC event object
                        function createFcEvent(event, startDatetime, endDatetime, isSegment) {
                            var status = event.extendedProps && event.extendedProps.status ? event.extendedProps.status : event.status || '';
                            var awaitingVenueConfirmation = !!(event.extendedProps && event.extendedProps.awaitingVenueConfirmation);
                            var venue = event.venue || (event.extendedProps && event.extendedProps.venue) || '';
                            var displayTitle = event.extendedProps && event.extendedProps.purpose ? event.extendedProps.purpose : (event.title || 'Facility Request');
                            var classNames = ['status-event', 'status-' + String(status || 'neutral').toLowerCase().replace(/\s+/g, '-')];
                            if (awaitingVenueConfirmation) classNames.push('awaiting-venue-confirmation-event');
                            classNames.push(gcalTone(status, awaitingVenueConfirmation));
                            if (eventMatchesRequestedSlot(event)) {
                                classNames.push('requested-reservation-match');
                            }

                            return {
                                id: isSegment
                                    ? String(event.id) + '-segment-' + String(startDatetime).substring(0, 10)
                                    : event.id,
                                title: displayTitle,
                                start: startDatetime,
                                end: endDatetime,
                                allDay: !!event.allDay,
                                backgroundColor: awaitingVenueConfirmation ? '#fffbeb' : 'transparent',
                                borderColor: awaitingVenueConfirmation ? '#d97706' : '#000000',
                                textColor: '#111827',
                                classNames: classNames,
                                extendedProps: Object.assign({}, event.extendedProps, {
                                    tooltipContent: createTooltipContent(event, event.extendedProps && event.extendedProps.displayStatus || status),
                                    status: status,
                                    venue: venue,
                                    venueClass: 'status-indicator',
                                    venueDotColor: '#000000',
                                    participants: !isPublicCalendar && event.extendedProps && event.extendedProps.expected_participants
                                        ? event.extendedProps.expected_participants
                                        : 0,
                                    statusClass: String(status || 'neutral').toLowerCase(),
                                    displayStatus: event.extendedProps && event.extendedProps.displayStatus || status,
                                    canonicalStart: String(event.start_datetime || startDatetime || '').replace(' ', 'T'),
                                    canonicalEnd: String(event.end_datetime || endDatetime || '').replace(' ', 'T'),
                                    isSegment: !!isSegment,
                                    gcalColor: event.backgroundColor || (event.extendedProps && event.extendedProps.backgroundColor) || ''
                                })
                            };
                        }

                        // Helper: check if event spans multiple days
                        function isMultiDay(startStr, endStr) {
                            var startDate = startStr.substring(0, 10);
                            var endDate = endStr.substring(0, 10);
                            return startDate !== endDate;
                        }

                        // Helper: create end-of-day datetime
                        function getEndOfDay(dateStr) {
                            return dateStr + 'T23:59:59';
                        }

                        // Helper: create start-of-day datetime
                        function getStartOfDay(dateStr) {
                            return dateStr + 'T00:00:00';
                        }

                        // Helper: get next day at 00:00 (for month view spanning)
                        function getNextDayStart(dateStr) {
                            var date = new Date(dateStr + 'T12:00:00Z');
                            date.setUTCDate(date.getUTCDate() + 1);
                            return date.toISOString().substring(0, 10) + 'T00:00:00';
                        }

                        function addCalendarDate(dateStr) {
                            var parts = dateStr.split('-').map(Number);
                            var date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
                            date.setUTCDate(date.getUTCDate() + 1);
                            return date.toISOString().substring(0, 10);
                        }

                        // Split multi-date timed reservations into one exact daily card.
                        // A Nov. 9–Nov. 13, 8:00 AM–12:00 PM request must render as
                        // 8:00 AM–12:00 PM on each of the five dates, not as one continuous
                        // span from 8:00 AM on Nov. 9 to 12:00 PM on Nov. 13.
                        function segmentTimedEventByDay(event, startDatetime, endDatetime) {
                            const isWholeDaySchedule = event.allDay
                                && event.extendedProps
                                && event.extendedProps.scheduleType === 'whole_day';
                            if (event.allDay && !isWholeDaySchedule) {
                                return [createFcEvent(event, startDatetime, endDatetime, false)];
                            }

                            const startDate = String(startDatetime).substring(0, 10);
                            const endDate = String(endDatetime).substring(0, 10);
                            const startTime = String(startDatetime).substring(11, 19);
                            const endTime = String(endDatetime).substring(11, 19);
                            const dailyEvent = Object.assign({}, event, { allDay: false });

                            if (!/^\d{4}-\d{2}-\d{2}$/.test(startDate) || !/^\d{4}-\d{2}-\d{2}$/.test(endDate)) {
                                return [createFcEvent(dailyEvent, startDatetime, endDatetime, false)];
                            }

                            if (startDate === endDate) {
                                return [createFcEvent(dailyEvent, startDatetime, endDatetime, false)];
                            }

                            const segments = [];
                            let segmentDate = startDate;

                            // A.5: an end time at or before the start time means the booking runs
                            // overnight (e.g. 4 PM to 2 AM): one span per night, which FullCalendar
                            // then draws up to midnight and continues on the next day.
                            if (endTime <= startTime) {
                                while (segmentDate < endDate) {
                                    const nextDate = addCalendarDate(segmentDate);
                                    segments.push(createFcEvent(
                                        dailyEvent,
                                        segmentDate + 'T' + startTime,
                                        nextDate + 'T' + endTime,
                                        true
                                    ));
                                    segmentDate = nextDate;
                                }
                                return segments;
                            }

                            while (segmentDate <= endDate) {
                                segments.push(createFcEvent(
                                    dailyEvent,
                                    segmentDate + 'T' + startTime,
                                    segmentDate + 'T' + endTime,
                                    true
                                ));
                                segmentDate = addCalendarDate(segmentDate);
                            }

                            return segments;
                        }

                        // Whole-day bookings sit in the all-day row at the top of the week and day
                        // views, as in Google Calendar, so the time grid keeps room for timed bookings.
                        function asAllDayRowEvent(segment) {
                            var props = segment.extendedProps || {};
                            if (props.scheduleType !== 'whole_day' || typeof segment.start !== 'string') return segment;
                            var day = segment.start.substring(0, 10);
                            if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) return segment;
                            return Object.assign({}, segment, { allDay: true, start: day, end: addCalendarDate(day) });
                        }

                        // Transform events based on view type
                        var isTimeGridView = viewType === 'timeGridWeek' || viewType === 'timeGridDay';
                        var isMonthView = viewType === 'dayGridMonth';

                        var mapped = [];

                        data.forEach(function(event) {
                            var startDatetime = event.start || '';
                            var endDatetime = event.end || '';

                            // Month view must also use exact per-day wall-clock ranges.
                            if (isMonthView) {
                                const canonicalStart = String(event.start_datetime || startDatetime).replace(' ', 'T');
                                const canonicalEnd = String(event.end_datetime || endDatetime).replace(' ', 'T');
                                const monthEvent = Object.assign({}, event, { allDay: !!event.allDay });
                                segmentTimedEventByDay(monthEvent, canonicalStart, canonicalEnd).forEach(function(segment) {
                                    mapped.push(segment);
                                });
                                return;
                            }

                            // Use the canonical reservation range for timed grid views so
                            // FullCalendar positions the event across its actual dates and times.
                            if (isTimeGridView) {
                                // Use canonical timestamps, not a month-view all-day end or a
                                // display-formatted value. This is the source of truth for geometry.
                                const canonicalStart = String(event.start_datetime || startDatetime).replace(' ', 'T');
                                const canonicalEnd = String(event.end_datetime || endDatetime).replace(' ', 'T');
                                const timedEvent = Object.assign({}, event, { allDay: !!event.allDay });
                                segmentTimedEventByDay(timedEvent, canonicalStart, canonicalEnd).forEach(function(segment) {
                                    mapped.push(asAllDayRowEvent(segment));
                                });
                            }
                        });

                        if (hasRequestedDateRange && hasRequestedTimeRange) {
                            const highlightStartTime = requestedStartTime.length === 5 ? requestedStartTime + ':00' : requestedStartTime;
                            const highlightEndTime = requestedEndTime.length === 5 ? requestedEndTime + ':00' : requestedEndTime;
                            // A.5: the highlight uses the same start/end as every booking block.
                            const highlightVisualEndTime = highlightEndTime;
                            let highlightDate = requestedStartDate;
                            while (highlightDate <= requestedEndDate) {
                                const requestedVenue = calendarParams.get('venue') || '';
                                const requestedEventEnd = highlightDate + 'T' + highlightEndTime;
                                const requestedVisualEnd = highlightDate + 'T' + highlightVisualEndTime;
                                mapped.push({
                                    id: 'requested-reservation-window-' + highlightDate,
                                    start: highlightDate + 'T' + highlightStartTime,
                                    end: requestedVisualEnd,
                                    display: 'background',
                                    allDay: false,
                                    editable: false,
                                    classNames: ['requested-reservation-window'],
                                    extendedProps: {
                                        canonicalStart: highlightDate + 'T' + highlightStartTime,
                                        canonicalEnd: highlightDate + 'T' + highlightEndTime
                                    }
                                });
                                if (!hasMatchingRequestedReservation) {
                                    mapped.push({
                                        id: 'requested-schedule-card-' + highlightDate,
                                        title: 'Requested schedule',
                                        start: highlightDate + 'T' + highlightStartTime,
                                        end: requestedVisualEnd,
                                        allDay: false,
                                        editable: false,
                                        startEditable: false,
                                        durationEditable: false,
                                        backgroundColor: '#ecfeff',
                                        borderColor: '#0891b2',
                                        textColor: '#164e63',
                                        classNames: ['requested-schedule-card'],
                                        extendedProps: {
                                            isRequestedSchedule: true,
                                            canonicalStart: highlightDate + 'T' + highlightStartTime,
                                            canonicalEnd: requestedEventEnd,
                                            venue: requestedVenue
                                        }
                                    });
                                }
                                highlightDate = addCalendarDate(highlightDate);
                            }
                        }

                        mapped = mapped.filter(passesLegendFilter);

                        // A.5: never hide bookings that start before the default 8 AM grid start.
                        if (String(viewType || '').indexOf('timeGrid') === 0 && window.calendar) {
                            var earliestHour = 8;
                            var viewStartKey = calendarDateKey(window.calendar.view.activeStart);
                            var viewEndKey = calendarDateKey(window.calendar.view.activeEnd);
                            mapped.forEach(function (segment) {
                                if (segment.allDay || segment.display === 'background' || typeof segment.start !== 'string') return;
                                var segmentEndKey = typeof segment.end === 'string' ? segment.end.substring(0, 10) : segment.start.substring(0, 10);
                                if (segment.start.substring(0, 10) >= viewEndKey || segmentEndKey < viewStartKey) return;
                                if (segment.start.substring(0, 10) < viewStartKey) { earliestHour = 0; return; }
                                var startHour = parseInt(segment.start.substring(11, 13), 10);
                                var startDay = segment.start.substring(0, 10);
                                var endDay = typeof segment.end === 'string' ? segment.end.substring(0, 10) : startDay;
                                if (endDay > startDay) {
                                    var endHour = parseInt(segment.end.substring(11, 13), 10);
                                    var endMinute = parseInt(segment.end.substring(14, 16), 10) || 0;
                                    if (endHour > 0 || endMinute > 0) earliestHour = 0; // overnight: show its next-day part
                                }
                                if (!isNaN(startHour)) earliestHour = Math.min(earliestHour, startHour);
                            });
                            var nextMinTime = String(earliestHour).padStart(2, '0') + ':00';
                            if (window.calendar.getOption('slotMinTime') !== nextMinTime) {
                                window.calendar.setOption('slotMinTime', nextMinTime);
                            }
                        }

                        console.log('✅ Rendered', mapped.length, 'segments for', viewType);
                        successCallback(mapped);
                        
                    })
                    .catch(function(error) {
                        if (error && error.name === 'AbortError') return; // superseded by a newer view
                        failureCallback(error);
                        pitfrCalendarFeed.showError(error, calendarEl);
                    });
            },
            eventContent: function(info) {
                function __esc(s) { var d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML; }
                function formatTimeTo12Hour(dateStr) {
                    if (!dateStr) return '';
                    // Parse the ISO string directly without timezone conversion
                    var parts = dateStr.substring(11, 19).split(':');
                    if (parts.length < 2) return '';
                    var hours = parseInt(parts[0], 10);
                    var minutes = parseInt(parts[1], 10);
                    var ampm = hours >= 12 ? 'PM' : 'AM';
                    hours = hours % 12 || 12;
                    minutes = minutes < 10 ? '0' + minutes : minutes;
                    return hours + ':' + minutes + ' ' + ampm;
                }
                
                var title = info.event.title || '';
                var eventProps = info.event.extendedProps || {};
                var status = eventProps.displayStatus || eventProps.status || info.event.status || '';
                var statusText = normalizeStatusLabel(status);

                // Google-style short times: "9am", "9:30am", "9 – 11am", "11am – 1pm".
                function gcalClock(dateStr) {
                    var parts = String(dateStr || '').substring(11, 16).split(':');
                    if (parts.length < 2 || parts[0] === '') return null;
                    var hours = parseInt(parts[0], 10);
                    var minutes = parseInt(parts[1], 10);
                    return {
                        num: (hours % 12 || 12) + (minutes ? ':' + String(minutes).padStart(2, '0') : ''),
                        mer: hours >= 12 ? 'pm' : 'am'
                    };
                }
                function toIso(value) {
                    if (!value) return '';
                    if (typeof value === 'string') return value;
                    return calendarDateKey(value) + 'T' + String(value.getHours()).padStart(2, '0') + ':' + String(value.getMinutes()).padStart(2, '0') + ':00';
                }
                var startIso = eventProps.canonicalStart || toIso(info.event.start);
                var endIso = eventProps.canonicalEnd || toIso(info.event.end);
                var startClock = gcalClock(startIso);
                var endClock = gcalClock(endIso);
                var startLabel = startClock ? startClock.num + startClock.mer : '';
                var rangeLabel = '';
                if (startClock && endClock) {
                    rangeLabel = startClock.mer === endClock.mer
                        ? startClock.num + ' – ' + endClock.num + endClock.mer
                        : startLabel + ' – ' + endClock.num + endClock.mer;
                } else {
                    rangeLabel = startLabel;
                }
                // Keep the full 12-hour range for screen readers.
                var fullRange = info.event.start && info.event.end
                    ? formatTimeTo12Hour(startIso) + ' to ' + formatTimeTo12Hour(endIso)
                    : '';

                var isWholeDay = info.event.allDay || eventProps.scheduleType === 'whole_day';
                var isMonthGrid = String(info.view.type || '').indexOf('dayGrid') === 0;
                var venueText = eventProps.venue ? String(eventProps.venue) : '';
                var showStatus = statusText && statusText !== 'Approved' && !eventProps.isRequestedSchedule;
                var srText = '<span class="sr-only">' + __esc([title, fullRange, venueText, statusText].filter(Boolean).join(', ')) + '</span>';

                if (isMonthGrid && !isWholeDay) {
                    return { html: '<div class="gcal-event gcal-event--chip" aria-hidden="true"><span class="gcal-dot"></span>'
                        + (startLabel ? '<span class="gcal-time">' + __esc(startLabel) + '</span>' : '')
                        + '<span class="gcal-title">' + __esc(title) + '</span></div>' + srText };
                }

                if (isMonthGrid) {
                    return { html: '<div class="gcal-event gcal-event--bar" aria-hidden="true"><span class="gcal-title">' + __esc(title) + '</span></div>' + srText };
                }

                if (info.event.allDay) {
                    var allDayMeta = [venueText, showStatus ? statusText : ''].filter(Boolean).join(' · ');
                    return { html: '<div class="gcal-event gcal-event--chip gcal-event--allday" aria-hidden="true">'
                        + '<span class="gcal-title">' + __esc(title) + '</span>'
                        + (allDayMeta ? '<span class="gcal-allday-meta">' + __esc(allDayMeta) + '</span>' : '')
                        + '</div>' + srText };
                }

                // A.5: bookings shorter than an hour get one line so the text is not cut mid-row.
                var segmentMinutes = info.event.start && info.event.end ? (info.event.end - info.event.start) / 60000 : 60;
                if (!info.event.allDay && segmentMinutes < 60) {
                    return { html: '<div class="gcal-event gcal-event--chip" aria-hidden="true">'
                        + '<span class="gcal-title">' + __esc(title) + '</span>'
                        + (startLabel ? '<span class="gcal-time gcal-time--short">' + __esc(rangeLabel) + '</span>' : '')
                        + '</div>' + srText };
                }

                // A.5: a booking that crosses midnight is drawn up to the day boundary; say so.
                var continuationNote = '';
                if (!info.event.allDay && info.isStart === false && info.isEnd === false) continuationNote = 'Continues all day';
                else if (!info.event.allDay && info.isEnd === false) continuationNote = 'Continues next day';
                else if (!info.event.allDay && info.isStart === false) continuationNote = 'From previous day';
                return { html: '<div class="gcal-event gcal-event--block" aria-hidden="true">'
                    + '<span class="gcal-title">' + __esc(title) + '</span>'
                    + (rangeLabel && !info.event.allDay ? '<span class="gcal-meta">' + __esc(isWholeDay ? 'Whole day' : rangeLabel) + '</span>' : '')
                    + (continuationNote ? '<span class="gcal-meta gcal-status">' + __esc(continuationNote) + '</span>' : '')
                    + (venueText ? '<span class="gcal-meta">' + __esc(venueText) + '</span>' : '')
                    + (showStatus ? '<span class="gcal-meta gcal-status">' + __esc(statusText) + '</span>' : '')
                    + '</div>' + srText };
            },
            eventClick: function(info) {
                if (isPublicCalendar) {
                    return;
                }

                if (currentRole === 'requestor' && !(info.event.extendedProps && info.event.extendedProps.isOwner)) {
                    return;
                }

                info.jsEvent.preventDefault();
                if (info.event.display === 'background'
                    || info.event.classNames.includes('requested-reservation-window')
                    || info.event.classNames.includes('requested-schedule-card')) {
                    return;
                }
                let requestId = info.event.extendedProps.facilityRequestId || info.event.id;
                if (requestId && !String(requestId).startsWith('requested-') && typeof openRequestDetails === 'function') {
                    openRequestDetails(requestId);
                }
            },
            dayCellDidMount: function(info) {
                var dayDate = calendarDateKey(info.date);
                var eventsOnDay = (window.allEventsData || []).filter(function(event) {
                    var startDatetime = event.start_datetime || event.start || '';
                    if (startDatetime.indexOf(' ') !== -1) {
                        startDatetime = startDatetime.replace(' ', 'T');
                    }
                    return startDatetime.slice(0, 10) === dayDate;
                });

                var totalParticipants = eventsOnDay.reduce(function(sum, event) {
                    var participants = event.extendedProps && event.extendedProps.expected_participants ? event.extendedProps.expected_participants : event.expected_participants || 0;
                    return sum + (parseInt(participants, 10) || 0);
                }, 0);

                var dayNumberEl = info.el.querySelector('.fc-daygrid-day-number');
                if (dayNumberEl) {
                    var statusContainer = dayNumberEl.querySelector('.day-status-icons');
                    if (!statusContainer) {
                        statusContainer = document.createElement('div');
                        statusContainer.className = 'day-status-icons';
                        dayNumberEl.appendChild(statusContainer);
                    }
                    statusContainer.innerHTML = '';

                    var statusSet = {};
                    eventsOnDay.forEach(function(event) {
                        var status = event.extendedProps && event.extendedProps.status ? event.extendedProps.status : event.status;
                        if (!status) {
                            return;
                        }
                        status = status.toString().trim();
                        if (['Approved', 'approved'].includes(status)) {
                            statusSet['approved'] = 'Approved';
                        } else if (['Pending', 'pending'].includes(status)) {
                            statusSet['pending'] = 'Pending';
                        } else if (['Rejected', 'rejected'].includes(status)) {
                            statusSet['rejected'] = 'Rejected';
                        } else if (['Under Review', 'under review', 'Under Review'].includes(status) || ['Conflict', 'Maintenance'].includes(status)) {
                            statusSet['review'] = 'Under Review';
                        }
                    });

                    Object.keys(statusSet).forEach(function(key) {
                        var icon = document.createElement('span');
                        icon.className = 'status-icon ' + key;
                        icon.textContent = key === 'approved' ? '✔' : (key === 'rejected' ? '✕' : '•');
                        icon.title = statusSet[key];
                        statusContainer.appendChild(icon);
                    });
                }

                var badge = info.el.querySelector('.daily-participants-badge');
                    if (totalParticipants > 0) {
                    if (!badge) {
                        badge = document.createElement('div');
                        badge.className = 'daily-participants-badge';
                        info.el.appendChild(badge);
                    }
                    // Use textContent and a small node to avoid injecting HTML
                    badge.textContent = String(totalParticipants) + ' ';
                    var small = document.createElement('small');
                    small.textContent = 'pax';
                    badge.appendChild(small);
                } else if (badge) {
                    badge.remove();
                }

                var hasMaxCapacity = eventsOnDay.some(function(event) {
                    return event.extendedProps && event.extendedProps.max_capacity_reached;
                });
                if (hasMaxCapacity) {
                    info.el.classList.add('max-capacity-reached');
                } else {
                    info.el.classList.remove('max-capacity-reached');
                }

                if (calendarDateKey(info.date) === localToday) {
                    info.el.classList.add('fc-today');
                }
            },
            dateClick: function(info) {
                if (isDateSelectionMode) {
                    var clickedDate = info.dateStr.slice(0, 10);
                    if (!selectionStartDate || selectionEndDate) {
                        selectionStartDate = clickedDate;
                        selectionEndDate = null;
                    } else if (clickedDate < selectionStartDate) {
                        selectionEndDate = selectionStartDate;
                        selectionStartDate = clickedDate;
                    } else {
                        selectionEndDate = clickedDate;
                    }

                    renderSelectedDateRange();
                    window.parent.postMessage({
                        type: 'venue-calendar-date-selected',
                        venue: calendarParams.get('venue') || '',
                        startDate: selectionStartDate,
                        endDate: selectionEndDate || ''
                    }, window.location.origin);
                    return;
                }

                if (currentRole === 'admin') {
                    document.getElementById('noReservationModal').classList.remove('hidden');
                    return;
                }

                var eventsOnDate = calendar.getEvents().filter(function(event) {
                    var eventStart = event.start;
                    var clickedDate = info.dateStr;
                    var eventDate = eventStart ? (typeof eventStart === 'string' ? eventStart.substring(0, 10) : calendarDateKey(eventStart)) : null;
                    return eventDate === clickedDate;
                });

                if (eventsOnDate.length === 0) {
                    document.getElementById('noReservationModal').classList.remove('hidden');
                }
            },
            loading: function(isLoading) {
                if (isLoading) {
                    if (!document.getElementById('calendar-loading')) {
                        var loadingDiv = document.createElement('div');
                        loadingDiv.id = 'calendar-loading';
                        loadingDiv.className = 'absolute inset-0 z-10 rounded-lg bg-white/95 p-4';
                        loadingDiv.setAttribute('role', 'status');
                        loadingDiv.setAttribute('aria-label', 'Loading calendar events');
                        loadingDiv.innerHTML = '<div class="grid gap-3" aria-hidden="true"><div class="h-12 animate-pulse rounded-xl bg-slate-200"></div><div class="grid grid-cols-7 gap-2"><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div><div class="h-20 animate-pulse rounded-lg bg-slate-100"></div></div><p class="text-center text-sm font-semibold text-slate-600">Loading calendar events...</p></div>';
                        calendarEl.style.position = 'relative';
                        calendarEl.appendChild(loadingDiv);
                    }
                } else {
                    var loading = document.getElementById('calendar-loading');
                    if (loading) loading.remove();
                }
            },
            eventDidMount: function(info) {
                if (info.event.display === 'background') {
                    return;
                }

                // Add tooltip on mount
                if (info.event.extendedProps.tooltipContent && typeof tippy !== 'undefined') {
                    tippy(info.el, {
                        content: info.event.extendedProps.tooltipContent,
                        allowHTML: true,
                        theme: 'light',
                        arrow: true,
                        placement: 'top',
                        interactive: false,
                        delay: [400, 0]
                    });
                }
                // Google-style colours come from CSS; the event's venue colour is passed as a variable.
                info.el.style.backgroundColor = '';
                info.el.style.borderColor = '';
                info.el.style.color = '';
                if (info.event.extendedProps.gcalColor) {
                    info.el.style.setProperty('--gcal-color', info.event.extendedProps.gcalColor);
                }
                if (info.event.extendedProps.requestUrl) {
                    info.el.style.cursor = 'pointer';
                }
                info.el.title = (info.event.title ? info.event.title + '\n' : '')
                    + (info.event.extendedProps.awaitingVenueConfirmation
                        ? 'Awaiting facility confirmation. Select to review this request.'
                        : 'Select to review request details.');

                refreshEventMarquees(info.el);
            }
        });

        window.calendar = calendar;
        setupLegendFilters(calendar);
        calendar.render();
        var cancelledToggle = document.getElementById('include-cancelled-events');
        if (cancelledToggle) {
            cancelledToggle.addEventListener('change', function() {
                calendar.refetchEvents();
            });
        }
        console.log('✅ Calendar initialized successfully');
    } catch (error) {
        console.error('❌ Calendar initialization failed:', error);
        var errorDiv = document.createElement('div');
        errorDiv.className = 'p-4 bg-red-50 border border-red-200 rounded-lg text-red-800';
        var strong = document.createElement('strong');
        strong.textContent = 'Calendar Error:';
        errorDiv.appendChild(strong);
        var msg = (error && error.message) ? error.message : '';
        errorDiv.appendChild(document.createTextNode(' ' + msg + '. Check console for details.'));
        calendarEl.parentNode.insertBefore(errorDiv, calendarEl);
    }
});
</script>
