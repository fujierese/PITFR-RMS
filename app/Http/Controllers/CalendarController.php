<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Services\AvailabilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $role = $request->get('role', $this->getUserRole($user));
        $dashboardData = $this->buildDashboardData($role, $user);

        return view('calendar.index', compact('role', 'dashboardData'));
    }

    public function getEvents(Request $request)
    {
        $user = auth()->user();
        $role = $this->getUserRole($user);

        $query = FacilityRequest::with([
            'user',
            'requestVenues',
            'requestEquipment',
            'reservationSchedule',
            'supplyOfficeReviewer',
            'approvedBy',
        ]);
        $includeCancelled = $user && $user->isAdmin() && $request->boolean('include_cancelled');
        if (! $includeCancelled) {
            $query->where('status', '!=', 'cancelled');
        }

        if ($user && $user->isAdmin()) {
            $requests = $query->get();
        } elseif ($user && $user->isCustodian()) {
            $requests = $this->getRequestsForCustodian($user, false);
        } elseif ($user && $role === 'requestor') {
            $requests = $query->where(function ($calendarQuery) use ($user): void {
                $calendarQuery->where('requested_by_id', $user->id)
                    ->orWhereIn('status', ['approved', 'pending']);
            })->get();
        } else {
            // Guest/public view should see only approved and pending requests for availability checking
            $requests = $query->whereIn('status', ['approved', 'pending'])->get();
        }

        $venueFilter = trim((string) $request->query('venue', ''));
        if ($venueFilter !== '') {
            $requests = $requests->filter(
                fn (FacilityRequest $facilityRequest): bool => collect($facilityRequest->getVenueNames())
                    ->contains(fn (string $name): bool => mb_strtolower(trim($name)) === mb_strtolower($venueFilter))
            )->values();
        }

        $requests->loadMissing('supplyOfficeReviewer', 'approvedBy');
        $assignedVenueNames = $user && ! $user->isAdmin() && $user->isCustodianVenue()
            ? $user->venues()->pluck('name')->map(fn (string $name): string => mb_strtolower(trim($name)))
            : collect();

        $events = $requests->flatMap(function($req) use ($role, $user, $venueFilter, $assignedVenueNames) {
            $requestVenueNames = collect($req->getVenueNames());
            if ($venueFilter !== '') {
                $requestVenueNames = $requestVenueNames->filter(
                    fn (string $name): bool => mb_strtolower(trim($name)) === mb_strtolower($venueFilter)
                );
            }
            if ($user && ! $user->isAdmin() && $user->isCustodianVenue()) {
                $requestVenueNames = $requestVenueNames->filter(
                    fn (string $name): bool => $assignedVenueNames->contains(mb_strtolower(trim($name)))
                );
            }

            if ($requestVenueNames->isEmpty()) {
                if ($req->getVenueNames() !== [] || $venueFilter !== '' || ($user && ! $user->isAdmin() && $user->isCustodianVenue())) {
                    return collect();
                }

                $requestVenueNames = collect([null]);
            }

            return $requestVenueNames->map(function (?string $eventVenueName) use ($req, $role, $user): array {
                if (
                    ! $user
                    || ($user->isRequestee() && $user->id !== $req->requested_by_id)
                ) {
                    return $this->toPublicCalendarEvent($req, $eventVenueName);
                }

                $venueNames = $eventVenueName !== null ? [$eventVenueName] : [];
                $canonicalSchedule = $req->getCanonicalCalendarSchedule($eventVenueName);
                $startDateTime = $canonicalSchedule['start'];
                $endDateTime = $canonicalSchedule['end'];
                // FIX-06: a whole-day reservation is 8:00 AM-5:00 PM on each date, sent as a
                // timed event ending on its end date (not an all-day event ending at midnight).
                $isAllDay = $canonicalSchedule['all_day'] && $canonicalSchedule['schedule_type'] !== 'whole_day';

            // Normalize every calendar payload boundary to Philippine local time.
            // The API sends wall-clock Manila values (without browser timezone conversion).
            $manilaTimezone = config('app.timezone', 'Asia/Manila');
            if (! $startDateTime instanceof \Illuminate\Support\Carbon) {
                $startDateTime = \Illuminate\Support\Carbon::parse($startDateTime, $manilaTimezone);
            }
            if (! $endDateTime instanceof \Illuminate\Support\Carbon) {
                $endDateTime = \Illuminate\Support\Carbon::parse($endDateTime, $manilaTimezone);
            }
            $startDateTime = $startDateTime->copy()->setTimezone($manilaTimezone);
            $endDateTime = $endDateTime->copy()->setTimezone($manilaTimezone);

            // Calendar design requirement:
            // - ReservationSchedule is authoritative for every timed reservation.
            // - Venue/request metadata supplies geometry only when no exact schedule exists.

            $eventStart = $startDateTime->copy()->format('Y-m-d\TH:i:s');
            $eventEnd = $endDateTime->copy()->format('Y-m-d\TH:i:s');

            $requestor = $req->user ?: $req->requester;
            $department = trim((string) ($req->department ?: ($requestor?->department ?? '')));
            $organization = trim((string) ($requestor?->office_or_organization ?? ''));
            if ($requestor?->requestor_type === 'outsider') {
                $organization = $organization !== '' ? $organization : 'External Requestor';
            } elseif ($organization === '') {
                $organization = null;
            }

            if ($department === '') {
                $department = $requestor?->department ?: 'N/A';
            }

            // Determine event color based on role and status
            $eventColor = $this->getEventColor($req, $role, $venueNames);
            $awaitingVenueConfirmation = $user
                && $user->isCustodianVenue()
                && $req->status === 'pending'
                && $req->venue_status === 'pending';

            if ($isAllDay && $eventEnd) {
                $eventEnd = $endDateTime->copy()->addDay()->startOfDay()->format('Y-m-d\TH:i:s');
            }

            return [
                'id' => $eventVenueName !== null
                    ? $req->id . '-' . substr(hash('sha256', mb_strtolower($eventVenueName)), 0, 8)
                    : $req->id,
                'title' => $req->name_of_activity . ' (' . $req->control_number . ')',
                'start' => $eventStart,
                'end' => $eventEnd,
                'start_datetime' => $startDateTime->copy()->format('Y-m-d H:i:s'),
                'end_datetime' => $endDateTime->copy()->format('Y-m-d H:i:s'),
                'allDay' => $isAllDay,
                'status' => $req->status,
                'venue' => implode(', ', $venueNames),
                'backgroundColor' => $eventColor['background'],
                'borderColor' => $eventColor['border'],
                'textColor' => $eventColor['text'],
                'className' => $eventColor['className'],
                'extendedProps' => [
                    'status' => ucfirst($req->status),
                    'displayStatus' => $awaitingVenueConfirmation
                        ? 'Awaiting facility confirmation'
                        : ucfirst(str_replace('_', ' ', (string) $req->status)),
                    'awaitingVenueConfirmation' => $awaitingVenueConfirmation,
                    'venue' => implode(', ', $venueNames),
                    'equipment' => $req->getEquipmentItems(),
                    'requestor' => $requestor ? $requestor->name : 'Unknown',
                    'assistedBy' => $req->supplyOfficeReviewer?->name ?? $req->approvedBy?->name,
                    'controlNumber' => $req->control_number,
                    'time' => $startDateTime->format('H:i:s'),
                    'endTime' => $endDateTime->format('H:i:s'),
                    'purpose' => $req->name_of_activity,
                    'department' => $department,
                    'organization' => $organization,
                    'participants' => $req->expected_participants,
                    'expected_participants' => $req->expected_participants,
                    'priority' => $req->priority ?? 'regular',
                    'isUrgent' => (bool) ($req->is_emergency ?? false),
                    'urgentReason' => $req->emergency_justification ?? null,
                    'venueStatus' => $req->venue_status,
                    'equipmentStatus' => $req->equipment_status,
                    'facilityRequestId' => $req->id,
                    'requestUrl' => route('request.show', $req->id),
                    'isOwner' => $role === 'requestor' && $user->id === $req->requested_by_id,
                    'scheduleType' => $canonicalSchedule['schedule_type'],
                    'scheduleSource' => $canonicalSchedule['source'],
                ],
            ];
            });
        });


        return response()->json($events);
    }

    private function toPublicCalendarEvent(FacilityRequest $request, ?string $venueName = null): array
    {
        $venueNames = $venueName !== null ? [$venueName] : $request->getVenueNames();
        $canonicalSchedule = $request->getCanonicalCalendarSchedule($venueName);
        $startDateTime = $canonicalSchedule['start'];
        $endDateTime = $canonicalSchedule['end'];

        $manilaTimezone = config('app.timezone', 'Asia/Manila');
        $startDateTime = $startDateTime instanceof \Illuminate\Support\Carbon
            ? $startDateTime->copy()->setTimezone($manilaTimezone)
            : \Illuminate\Support\Carbon::parse($startDateTime, $manilaTimezone);
        $endDateTime = $endDateTime instanceof \Illuminate\Support\Carbon
            ? $endDateTime->copy()->setTimezone($manilaTimezone)
            : \Illuminate\Support\Carbon::parse($endDateTime, $manilaTimezone);

        // FIX-06: same rule as the full feed (whole-day = timed 8:00 AM-5:00 PM).
        $isAllDay = $canonicalSchedule['all_day'] && $canonicalSchedule['schedule_type'] !== 'whole_day';
        $eventEnd = $isAllDay ? $endDateTime->copy()->addDay()->startOfDay() : $endDateTime;
        $status = (string) $request->status;
        $statusColors = match ($status) {
            'approved' => ['background' => '#10B981', 'border' => '#059669'],
            'pending' => ['background' => '#F59E0B', 'border' => '#D97706'],
            default => ['background' => '#6B7280', 'border' => '#4B5563'],
        };
        $eventColor = $this->getVenueColor($venueNames) ?? $statusColors;

        return [
            'id' => 'public-' . hash_hmac(
                'sha256',
                (string) $request->getKey() . '|' . (string) $venueName,
                config('app.key')
            ),
            'title' => (string) $request->name_of_activity,
            'start' => $startDateTime->format('Y-m-d\TH:i:s'),
            'end' => $eventEnd->format('Y-m-d\TH:i:s'),
            // FIX-06: the exact schedule, so the calendar splits multi-day bookings per day
            // and the tooltip shows the real dates and daily times.
            'start_datetime' => $startDateTime->format('Y-m-d H:i:s'),
            'end_datetime' => $endDateTime->format('Y-m-d H:i:s'),
            'allDay' => $isAllDay,
            'status' => $status,
            'venue' => implode(', ', $venueNames),
            'backgroundColor' => $eventColor['background'],
            'borderColor' => $eventColor['border'],
            'textColor' => '#FFFFFF',
        ];
    }

    private function getEventColor($request, $role = null, array $venueNames = [])
    {
        $status = strtolower((string) ($request->status ?? ''));
        $venueColor = $this->getVenueColor($venueNames);

        if ($venueColor !== null) {
            return $venueColor + ['text' => '#FFFFFF', 'className' => 'venue-event'];
        }

        return match ($status) {
            'approved' => [
                'background' => '#10B981',
                'border' => '#059669',
                'text' => '#FFFFFF',
                'className' => 'approved-event',
            ],
            'pending' => [
                'background' => '#F59E0B',
                'border' => '#D97706',
                'text' => '#111827',
                'className' => 'pending-event',
            ],
            'needs_reschedule' => [
                'background' => '#F97316',
                'border' => '#EA580C',
                'text' => '#FFFFFF',
                'className' => 'needs-reschedule-event',
            ],
            'rejected' => [
                'background' => '#DC2626',
                'border' => '#B91C1C',
                'text' => '#FFFFFF',
                'className' => 'rejected-event',
            ],
            'cancelled' => [
                'background' => '#E2E8F0',
                'border' => '#94A3B8',
                'text' => '#475569',
                'className' => 'neutral-event',
            ],
            default => [
                'background' => '#E5E7EB',
                'border' => '#CBD5E1',
                'text' => '#111827',
                'className' => 'neutral-event',
            ],
        };
    }

    private function getVenueColor(array $venueNames): ?array
    {
        foreach ($venueNames as $venueName) {
            $normalized = mb_strtolower(trim((string) $venueName));
            $color = match ($normalized) {
                'chic',
                'chic conference hall',
                'conference hall & interaction center (chic)',
                'conference hall and interaction center (chic)' => ['background' => '#DC2626', 'border' => '#B91C1C'],
                'balay alumni',
                'balay alumni hall' => ['background' => '#2563EB', 'border' => '#1D4ED8'],
                'gym',
                'gymnasium',
                'pit multi-purpose gymnasium',
                'pit multi purpose gymnasium' => ['background' => '#92400E', 'border' => '#78350F'],
                'covered court',
                'covered courts',
                'oval',
                'oval ground',
                'oval grounds' => ['background' => '#16A34A', 'border' => '#15803D'],
                default => null,
            };

            if ($color !== null) {
                return $color;
            }
        }

        return null;
    }

    private function getUserRole($user)
    {
        if (! $user) {
            return 'guest';
        }

        if ($user->isAdmin()) {
            return 'admin';
        } elseif ($user->isCustodian()) {
            return 'custodian';
        } else {
            return 'requestor';
        }
    }

    private function buildDashboardData(string $role, $user = null): array
    {
        $today = now()->toDateString();
        $data = [
            'role' => $role,
            'roleLabel' => match($role) {
                'guest' => 'Guest',
                'requestor' => 'Requestor',
                'custodian' => 'Custodian',
                'admin' => 'Administrator',
                default => 'User',
            },
            'showCreateRequest' => $role === 'requestor',
            'showLoginCTA' => $role === 'guest',
            'showUserManagement' => $role === 'admin',
            'showFinalApproval' => $role === 'admin',
            'showUsageReports' => $role === 'admin',
            'showExport' => $role === 'admin',
            'showInventory' => $role === 'custodian',
            'showAuditLogs' => $role === 'admin',
            'showHowToRequest' => false,
            'showViewOnlyCalendar' => $role === 'guest',
            'showStatsCards' => $role === 'requestor',
            'showVerificationQueue' => $role === 'custodian',
        ];

        if ($role === 'requestor' && $user) {
            $personalRequests = FacilityRequest::with(['requestVenues', 'requestEquipment', 'reservationSchedule'])
                ->where('requested_by_id', $user->id)
                ->where('status', '!=', 'cancelled')
                ->upcomingReservation()
                ->orderByDesc('created_at')
                ->get();

            $data['stats'] = [
                'upcoming' => $personalRequests->filter(function ($request) {
                    $schedule = $request->reservationSchedule;
                    $start = $schedule ? $schedule->start_datetime : $request->start_date;
                    return $start && optional($start)->toDateString() >= now()->toDateString();
                })->count(),
                'pending' => $personalRequests->where('status', 'pending')->count(),
                'approved' => $personalRequests->where('status', 'approved')->count(),
            ];
            $data['personalRequests'] = $personalRequests;
        }

        if ($role === 'custodian' && $user) {
            $data['custodianType'] = $user->custodianType() ?? 'venue';
            $data['verificationQueue'] = $this->getRequestsForCustodian($user);
            $data['inventory'] = Equipment::where('custodian_id', $user->id)->get();
            $data['verificationSummary'] = [
                'pending' => $data['verificationQueue']->where('status', 'pending')->count(),
                'approved' => $data['verificationQueue']->where('status', 'approved')->count(),
                'rejected' => $data['verificationQueue']->where('status', 'rejected')->count(),
            ];
        }

        if ($role === 'admin') {
            $data['finalApprovalQueue'] = FacilityRequest::where('status', 'pending')
                ->where('venue_status', 'approved')
                ->where('equipment_status', 'approved')
                ->upcomingReservation()
                ->orderByDesc('created_at')
                ->get();
            $data['finalSummary'] = [
                'total' => $data['finalApprovalQueue']->count(),
                'pending' => $data['finalApprovalQueue']->where('status', 'pending')->count(),
            ];
        }

        if ($role === 'admin') {
            $data['userCount'] = User::count();
            $data['totalRequests'] = FacilityRequest::count();
            $data['latestRequests'] = FacilityRequest::upcomingReservation()
                ->orderByDesc('created_at')
                ->limit(5)
                ->get();
        }

        return $data;
    }

    private function getRequestsForCustodian($user, bool $upcomingOnly = true)
    {
        if (! $user) {
            return collect([]);
        }

        if ($user->isCustodianVenue()) {
            $venueNames = $user->venues()->pluck('name');
            if ($venueNames->isEmpty()) {
                return collect([]);
            }

            $query = FacilityRequest::where('status', '!=', 'cancelled')
                ->where(function ($query) use ($venueNames) {
                foreach ($venueNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesVenue($name));
                }
            });
            if ($upcomingOnly) {
                $query->upcomingReservation();
            }

            return $query->orderByDesc('created_at')->get();
        }

        if ($user->isCustodianEquipment()) {
            $equipmentNames = Equipment::where('custodian_id', $user->id)->pluck('name');
            if ($equipmentNames->isEmpty()) {
                return collect([]);
            }

            $query = FacilityRequest::where('status', '!=', 'cancelled')
                ->where(function ($query) use ($equipmentNames) {
                foreach ($equipmentNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($name));
                }
            });
            if ($upcomingOnly) {
                $query->upcomingReservation();
            }

            return $query->orderByDesc('created_at')->get();
        }

        return collect([]);
    }

    public function approveRequest(Request $request, $id)
    {
        $facilityRequest = FacilityRequest::findOrFail($id);
        $user = auth()->user();
        $type = $request->validate([
            'type' => ['nullable', 'in:venue,equipment'],
        ])['type'] ?? null;

        $this->authorize('approve', $facilityRequest);
        abort_unless($user->isAdmin() || in_array($type, ['venue', 'equipment'], true), 403);
        if ($cutoff = \App\Support\ApprovalCutoff::reason($facilityRequest)) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'error' => $cutoff], 422)
                : redirect()->back()->withErrors(['approval' => $cutoff]);
        }

        if ($user->isAdmin()) {
            abort_unless($type === null, 403);

            return app(RequestActionController::class)->supplyFinalApproval($facilityRequest, $request);
        } else {
            $mayApproveVenue = $type === 'venue' && $user->isCustodianVenue()
                && collect($user->venues()->pluck('name'))->map(fn ($name) => mb_strtolower($name))
                    ->intersect(collect($facilityRequest->getVenueNames())->map(fn ($name) => mb_strtolower($name)))->isNotEmpty();
            $mayApproveEquipment = $type === 'equipment' && $user->isCustodianEquipment()
                && ! empty($facilityRequest->getAssignedEquipmentForCustodian($user->id));

            abort_unless($mayApproveVenue || $mayApproveEquipment, 403);
        }

        if (! $user->isAdmin() && $user->isCustodianVenue() && $type === 'venue') {
            $facilityRequest->venue_status = 'approved';
            $facilityRequest->save();
        } elseif (! $user->isAdmin() && $user->isCustodianEquipment() && $type === 'equipment') {
            // FIX-004-DEC11: record THIS custodian's endorsement; the equipment stage is complete
            // only when every required item is endorsed (not when any one custodian approves).
            $statuses = (array) ($facilityRequest->equipment_custodian_statuses ?? []);
            $statuses[(string) $user->id] = 'approved';
            $facilityRequest->equipment_custodian_statuses = $statuses;
            $facilityRequest->recomputeEquipmentStatus();
            $facilityRequest->recordApprovalSignature('equipment', $user);
            $facilityRequest->save();
            $facilityRequest->addHistory('custodian_endorsed', 'Equipment request verified and endorsed by ' . $user->name, $user->id);
        }

        return response()->json(['message' => 'Request approved successfully']);
    }

    public function checkConflicts(Request $request)
    {
        $request->validate([
            'venues' => 'required|array',
            'venues.*' => 'required|string|max:255',
            'start_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'end_time' => 'required|date_format:H:i',
            'exclude_request_id' => 'nullable|integer|exists:facility_requests,id'
        ]);

        $venues = $request->venues;
        $excludeId = $request->exclude_request_id;
        $startDate = $request->start_date;
        $endDate = $request->end_date ?? $request->start_date;
        $scheduleRange = \App\Models\FacilityRequest::normalizeScheduleRange($startDate, $request->start_time, $endDate, $request->end_time);
        $requestedStart = $scheduleRange['start'];
        $requestedEnd = $scheduleRange['end'];
        if (! $requestedStart || ! $requestedEnd || $requestedEnd->lte($requestedStart)) {
            return response()->json([
                'has_conflicts' => false,
                'conflicts' => [],
                'message' => 'End date and time must be after the start date and time.',
            ], 422);
        }

        $conflicts = [];

        foreach ($venues as $venue) {
            $venueConflicts = FacilityRequest::with('reservationSchedule')
                ->where('status', 'approved')
                ->where(fn ($query) => $query->matchesVenue($venue))
                ->when($excludeId, function($query) use ($excludeId) {
                    return $query->where('id', '!=', $excludeId);
                })
                ->get()
                ->filter(function($conflict) use ($venue, $requestedStart, $requestedEnd) {
                    return $conflict->overlapsVenueScheduleRange($venue, $requestedStart, $requestedEnd);
                });

            if ($venueConflicts->count() > 0) {
                $conflicts[$venue] = $venueConflicts->map(function($conflict) {
                    return [
                        'start_date' => $conflict->start_date->format('M d, Y'),
                        'end_date' => $conflict->end_date ? $conflict->end_date->format('M d, Y') : null,
                        'time' => $conflict->start_time,
                    ];
                });
            }
        }

        return response()->json([
            'has_conflicts' => count($conflicts) > 0,
            'conflicts' => $conflicts,
            'message' => count($conflicts) > 0
                ? 'Conflicts detected with existing reservations'
                : 'No conflicts found'
        ]);
    }

    public function checkRequestAvailability(Request $request, FacilityRequest $facilityRequest)
    {
        $validated = $request->validate([
            'venue' => ['required', 'string', 'max:255'],
        ]);
        $user = $request->user();

        abort_unless($user, 403);

        try {
            return DB::transaction(function () use ($facilityRequest, $validated, $user): \Illuminate\Http\JsonResponse {
                $lockedRequest = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
                $pendingRevision = $lockedRequest->revisionHistories()->where('status', 'pending')->first();
                $revisionResponses = $pendingRevision?->responses ?? [];
                $requestorAccepted = $pendingRevision
                    && in_array(
                        $revisionResponses[(string) $lockedRequest->requested_by_id] ?? 'pending',
                        ['accepted', 'not_required'],
                        true,
                    );
                $isSupplyOfficeReview = $user->isAdmin()
                    && $lockedRequest->status === 'pending'
                    && $lockedRequest->supply_office_review_status === 'pending'
                    && $lockedRequest->venue_status === 'approved';
                $isVenueCustodianReview = $user->isCustodianVenue()
                    && $lockedRequest->status === 'pending'
                    && $lockedRequest->supply_office_review_status === 'pending'
                    && $lockedRequest->venue_status === 'pending'
                    && $user->venues()
                        ->whereIn('name', $lockedRequest->getVenueNames())
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['venue']))])
                        ->exists();
                $isRevisionVenueReview = $pendingRevision
                    && $requestorAccepted
                    && $user->isCustodianVenue()
                    && in_array((string) ($revisionResponses[(string) $user->id] ?? 'pending'), ['pending', 'accepted'], true)
                    && $user->venues()
                        ->whereIn('name', $pendingRevision->new_venue ?? [])
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['venue']))])
                        ->exists();

                abort_unless($isSupplyOfficeReview || $isVenueCustodianReview || $isRevisionVenueReview, 403);

                if ($pendingRevision && ! $isRevisionVenueReview) {
                    return response()->json([
                        'available' => false,
                        'message' => 'A suggested schedule is awaiting responses. Availability review is paused.',
                    ], 409);
                }

                $venueName = collect($lockedRequest->getVenueNames())
                    ->first(fn (string $name): bool => mb_strtolower(trim($name)) === mb_strtolower(trim($validated['venue'])));
                abort_unless($venueName !== null, 422, 'The selected facility is not part of this request.');

                $availability = app(AvailabilityService::class);
                if ($isRevisionVenueReview && $pendingRevision) {
                    $proposedResources = new FacilityRequest([
                        'venue' => $pendingRevision->new_venue ?? [],
                        'equipment' => $pendingRevision->new_equipment ?? [],
                        'equipment_quantities' => $pendingRevision->new_equipment_quantities ?? [],
                    ]);
                    $availability->lockResourcesForFacilityRequests($lockedRequest, $proposedResources);
                    $conflict = $availability->checkRevisionVenueAvailability($lockedRequest, $pendingRevision, $venueName);

                    return response()->json([
                        'available' => $conflict === null,
                        'message' => $conflict ?? 'The proposed facility schedule is available.',
                    ]);
                }

                $availability->lockResourcesForFacilityRequests($lockedRequest);
                if ($isVenueCustodianReview) {
                    // Follow-up fixes: the custodian's own venue only; waiting requests are a warning.
                    $result = $availability->checkVenueForCustodian($lockedRequest, $venueName);

                    return response()->json([
                        'available' => $result['conflict'] === null,
                        'conflict' => $result['conflict'] !== null,
                        'warning' => $result['warning'],
                        'message' => $result['conflict'] !== null
                            ? 'Conflict: ' . $result['conflict']
                            : 'No conflict found.' . ($result['warning'] ? ' ' . $result['warning'] : ''),
                    ]);
                }
                // Unified workflow: actual conflicts block; pending requests are named as a warning.
                $conflict = $availability->checkFacilityRequestForReview($lockedRequest);
                $warning = $conflict === null ? $availability->pendingOverlapWarningForRequest($lockedRequest) : null;

                return response()->json([
                    'available' => $conflict === null,
                    'conflict' => $conflict !== null,
                    'warning' => $warning,
                    'message' => $conflict !== null
                        ? 'Conflict: ' . $conflict
                        : 'No conflict found.' . ($warning ? ' ' . $warning : ''),
                ]);
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::error('Availability check failed', [
                'request_id' => $facilityRequest->getKey(),
                'venue' => $validated['venue'],
                'user_id' => $user->getKey(),
                'role' => $user->role,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'available' => false,
                'message' => 'The schedule could not be checked because the server is temporarily unavailable. Please try again.',
            ], 503);
        }
    }
}
