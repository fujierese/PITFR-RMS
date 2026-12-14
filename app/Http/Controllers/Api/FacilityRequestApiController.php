<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FacilityRequest;
use App\Models\Equipment;
use App\Models\Venue;
use App\Models\User;
use App\Notifications\RequestStatusChanged;
use App\Services\AvailabilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FacilityRequestApiController extends Controller
{
    public function __construct(private readonly AvailabilityService $availabilityService)
    {
    }

    // No middleware needed for API controller
    // Authentication is handled per-route

    public function index(Request $request)
    {
        $user = Auth::user();
        
        // Require authentication - avoid returning unfiltered data when no user present
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        
        $query = FacilityRequest::upcomingReservation();

        // Filter based on user role
        if ($user->isRequestee()) {
            $query->where('requested_by_id', $user->id);
        } elseif ($user->isCustodian()) {
            if ($user->isCustodianVenue()) {
                $venueNames = $user->venues()->pluck('name');
                $query->where(function ($q) use ($venueNames) {
                    foreach ($venueNames as $venueName) {
                        $q->orWhere(fn ($subQuery) => $subQuery->matchesVenue($venueName));
                    }
                    if ($venueNames->isEmpty()) {
                        $q->whereRaw('1 = 0');
                    }
                });
            } elseif ($user->isCustodianEquipment()) {
                $equipmentNames = Equipment::where(function ($equipmentQuery) use ($user): void {
                    $equipmentQuery->where('custodian_id', $user->id)
                        ->orWhereJsonContains('authorized_custodian_ids', (string) $user->id)
                        ->orWhereJsonContains('authorized_custodian_ids', $user->id);
                })->pluck('name');
                $query->where(function ($q) use ($equipmentNames) {
                    foreach ($equipmentNames as $equipmentName) {
                        $q->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($equipmentName));
                    }
                    if ($equipmentNames->isEmpty()) {
                        $q->whereRaw('1 = 0');
                    }
                });
            }
        } elseif (! $user->isAdmin()) {
            abort(403, 'This account cannot view facility requests.');
        }

        $requests = $query->orderByDesc('created_at')->paginate(20);
        if ($user->isCustodian()) {
            $assignedEquipment = $user->isCustodianEquipment()
                ? Equipment::where(function ($equipmentQuery) use ($user): void {
                    $equipmentQuery->where('custodian_id', $user->id)
                        ->orWhereJsonContains('authorized_custodian_ids', (string) $user->id)
                        ->orWhereJsonContains('authorized_custodian_ids', $user->id);
                })->pluck('name')->map(fn (string $name): string => mb_strtolower($name))->all()
                : [];

            $requests->through(function (FacilityRequest $facilityRequest) use ($user, $assignedEquipment): array {
                $equipmentQuantities = array_filter(
                    $facilityRequest->getEquipmentQuantities(),
                    fn ($quantity, $name): bool => in_array(mb_strtolower((string) $name), $assignedEquipment, true),
                    ARRAY_FILTER_USE_BOTH
                );

                return [
                    'id' => $facilityRequest->id,
                    'control_number' => $facilityRequest->control_number,
                    'name_of_activity' => $facilityRequest->name_of_activity,
                    'start_date' => $facilityRequest->start_date?->toDateString(),
                    'end_date' => $facilityRequest->end_date?->toDateString(),
                    'start_time' => $facilityRequest->start_time,
                    'end_time' => $facilityRequest->end_time,
                    'venue' => $facilityRequest->getVenueNames(),
                    'equipment_quantities' => $equipmentQuantities,
                    'status' => $facilityRequest->status,
                    'venue_status' => $user->isCustodianVenue() ? $facilityRequest->venue_status : null,
                    'equipment_status' => $user->isCustodianEquipment() ? $facilityRequest->equipment_status : null,
                ];
            });
        }

        return response()->json($requests);
    }

    public function store(Request $request)
    {
        $this->authorize('create', FacilityRequest::class);
        $user = Auth::user();
        // REQ-14: a retried call with the same Idempotency-Key returns the request the
        // first call created instead of making a second one.
        $submissionToken = FacilityRequest::normalizeSubmissionToken($request->header('Idempotency-Key'));
        if ($user && ($alreadySubmitted = FacilityRequest::findBySubmissionToken((int) $user->id, $submissionToken))) {
            return response()->json([
                'success' => true,
                'request' => $alreadySubmitted,
                'message' => 'This request was already submitted; it was not created again.',
            ], 200);
        }
        if ($user?->isOutsider() && $request->boolean('is_emergency')) {
            throw ValidationException::withMessages([
                'is_emergency' => 'Urgent processing is available only to Institute requestors.',
            ]);
        }
        $request->merge([
            'start_date' => $request->input('start_date', $request->input('requesting_date')),
            'end_date' => $request->input('end_date', $request->input('requesting_end_date')),
            'start_time' => $request->input('start_time', $request->input('time')),
        ]);

        $reservationDuration = strtolower((string) $request->input('reservation_duration', 'specific_time'));
        if (in_array($reservationDuration, ['whole_day', 'whole-day', 'whole day'], true)) {
            $request->merge([
                'start_time' => '08:00',
                'end_time' => '17:00',
            ]);
        }

        $validated = $request->validate([
            'reservation_duration' => ['nullable', 'in:specific_time,whole_day,whole-day,whole day'],
            'name_of_activity' => 'required|string|max:200',
            'expected_participants' => 'required|integer|min:1|max:100000',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            // REQ-11: same rule as the web form: one active venue and a full schedule;
            // equipment is optional and checked for the same schedule.
            'venue' => 'required|array|min:1|max:1',
            'venue.*' => [
                'required',
                'string',
                'max:255',
                Rule::exists('venues', 'name')->where('is_active', true),
            ],
            'equipment' => 'nullable|array',
            'equipment.*' => [
                'required',
                'string',
                'distinct:ignore_case',
                Rule::exists('equipment', 'name')->where('is_active', true),
            ],
            'equipment_quantities' => 'nullable|array',
            'equipment_quantities.*' => \App\Support\EquipmentQuantity::rules(required: true),
            'other_venue' => 'prohibited',
            // REQ-19: the type of school activity, for a venue that asks for it (the Gym).
            'activity_type' => ['nullable', 'string', Rule::in(array_keys(\App\Support\VenueRules::ACTIVITY_TYPES))],
            'activity_type_detail' => ['nullable', 'string', 'max:200'],
            'department' => 'required|string|max:100',
            'is_emergency' => 'nullable|boolean',
            'emergency_justification' => 'required_if:is_emergency,1|nullable|string|max:1000',
            'emergency_office' => ['required_if:is_emergency,1', 'nullable', Rule::in(['CHED', 'OP', 'OVP'])],
        ], [
            'venue.required' => 'Choose a facility. Every request needs at least one facility; equipment is requested together with a facility.',
            'venue.min' => 'Choose a facility. Every request needs at least one facility; equipment is requested together with a facility.',
            'venue.*.exists' => 'Choose an active facility. Facilities that are no longer available cannot be requested.',
            'other_venue.prohibited' => '"Others" is not a facility. Choose one of the listed facilities.',
            'equipment.*.distinct' => 'Each equipment item can be listed only once.',
        ] + \App\Support\EquipmentQuantity::messages('equipment_quantities.*'));

        // REQ-19: outsiders cannot book venues closed to them, and a venue that asks for
        // it needs the type of school activity.
        $closedApiVenues = \App\Support\VenueRules::closedVenuesFor($user, $validated['venue'] ?? []);
        if ($closedApiVenues !== []) {
            throw ValidationException::withMessages(['venue' => \App\Support\VenueRules::closedVenueMessage($closedApiVenues)]);
        }
        foreach ($validated['venue'] ?? [] as $apiVenueName) {
            if ($activityError = \App\Support\VenueRules::activityTypeError($apiVenueName, $validated['activity_type'] ?? null, $validated['activity_type_detail'] ?? null)) {
                throw ValidationException::withMessages(['activity_type' => $activityError]);
            }
        }

        // REQ-12: every selected item has a quantity, and every quantity has an item.
        $selectedApiEquipment = $validated['equipment'] ?? [];
        $apiQuantities = $validated['equipment_quantities'] ?? [];
        $unmatchedQuantities = \App\Support\EquipmentQuantity::unmatched($apiQuantities, $selectedApiEquipment);
        if ($unmatchedQuantities !== []) {
            throw ValidationException::withMessages(['equipment_quantities' => \App\Support\EquipmentQuantity::unmatchedMessage($unmatchedQuantities)]);
        }
        $missingQuantities = array_values(array_filter(
            $selectedApiEquipment,
            static fn (string $item): bool => ! array_key_exists($item, $apiQuantities)
        ));
        if ($missingQuantities !== []) {
            throw ValidationException::withMessages(['equipment_quantities' => 'Enter a quantity for ' . implode(', ', $missingQuantities) . '.']);
        }

        if (
            ($validated['reservation_duration'] ?? 'specific_time') === 'specific_time'
            && $validated['start_time'] <= '05:00'
        ) {
            throw ValidationException::withMessages([
                'start_time' => 'Reservations cannot start between 12:00 AM and 5:00 AM. Choose a start time after 5:00 AM or use the Whole Day option.',
            ]);
        }
        if (
            ($validated['reservation_duration'] ?? 'specific_time') === 'specific_time'
            && $validated['end_time'] <= '05:00'
        ) {
            throw ValidationException::withMessages([
                'end_time' => 'Reservations cannot end between 12:00 AM and 5:00 AM. Choose an end time after 5:00 AM or use the Whole Day option.',
            ]);
        }

        $validated['reservation_duration'] = strtolower((string) ($validated['reservation_duration'] ?? 'specific_time'));
        $scheduleRange = FacilityRequest::resolveReservationDuration(
            $validated['reservation_duration'],
            $validated['start_date'],
            $validated['start_time'],
            $validated['end_date'] ?? $validated['start_date'],
            $validated['end_time']
        );
        $validated['start_time'] = $scheduleRange['start']->format('H:i');
        $validated['end_time'] = $scheduleRange['end']->format('H:i');
        $validated['end_date'] = $scheduleRange['end']->toDateString();

        $requestedStart = $scheduleRange['start'];
        $requestedEnd = $scheduleRange['end'];
        if (! $requestedStart || ! $requestedEnd || $requestedEnd->lte($requestedStart)) {
            return response()->json([
                'success' => false,
                'error' => 'End date and time must be after the start date and time.',
            ], 422);
        }
        if (! empty($validated['is_emergency'])
            && ($requestedStart->toDateString() !== now()->toDateString()
                || $requestedEnd->toDateString() !== now()->toDateString())) {
            throw ValidationException::withMessages([
                'is_emergency' => 'Urgent requests must be submitted and held entirely on the same local calendar day.',
            ]);
        }
        if (! empty($validated['is_emergency']) && $requestedStart->lt(now()->startOfMinute())) {
            throw ValidationException::withMessages([
                'is_emergency' => 'Urgent reservations must start at the current time or later.',
            ]);
        }

        // Check equipment availability
        $quantities = [];
        if (!empty($validated['equipment'])) {
            foreach ($validated['equipment'] as $item) {
                $qty = (int) $validated['equipment_quantities'][$item];
                $quantities[$item] = $qty;

                $eq = Equipment::whereRaw('LOWER(name) = ?', [strtolower($item)])->first();

                if (!$eq || ! $eq->is_active) {
                    return response()->json([
                        'success' => false,
                        'error' => "Equipment '{$item}' is not available for requests."
                    ], 422);
                }

                $equipmentAvailability = $this->availabilityService->checkEquipmentAvailability($item, $qty, $requestedStart ?? null, $requestedEnd ?? null);

                if (!$equipmentAvailability['available']) {
                    return response()->json([
                        'success' => false,
                        'error' => $equipmentAvailability['message'] ?? "Sorry, only {$equipmentAvailability['available_qty']} unit(s) of '{$item}' available."
                    ], 422);
                }
            }
        }

        $isUrgentRequest = !empty($validated['is_emergency']) && (bool) $validated['is_emergency'];
        // Urgent requests are flagged for human Supply Office review; they do not
        // automatically override conflicts at final approval.
        if (!empty($validated['venue']) && !$isUrgentRequest) {
            $venueAvailability = $this->availabilityService->checkVenueAvailability($validated['venue'][0] ?? '', $requestedStart, $requestedEnd);
            if (!$venueAvailability['available']) {
                return response()->json([
                    'success' => false,
                    'error' => $venueAvailability['message'] ?? 'Scheduling conflict detected with selected facilities and dates.'
                ], 422);
            }
        }

        DB::beginTransaction();

        try {
            $candidate = new FacilityRequest([
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'] ?? $validated['start_date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'venue' => $validated['venue'] ?? [],
                'equipment' => $validated['equipment'] ?? [],
                'equipment_quantities' => $quantities,
            ]);
            $this->availabilityService->lockResourcesForFacilityRequests($candidate);
            $availabilityMessage = $this->availabilityService->checkFacilityRequest(
                $candidate,
                null,
                $isUrgentRequest
            );
            if ($availabilityMessage) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'error' => $availabilityMessage,
                ], 422);
            }

            $fr = FacilityRequest::create([
                ...($submissionToken !== null && FacilityRequest::submissionTokensEnabled() ? ['submission_token' => $submissionToken] : []),
                'control_number' => FacilityRequest::generateControlNumber(),
                'date_requested' => now()->toDateString(),
                'department' => $validated['department'],
                'name_of_activity' => $validated['name_of_activity'],
                'expected_participants' => $validated['expected_participants'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'] ?? $validated['start_date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'venue' => $validated['venue'] ?? [],
                'equipment' => $validated['equipment'] ?? [],
                'equipment_quantities' => $quantities,
                'requested_by_id' => $user->id,
                'status' => 'pending',
                'venue_status' => 'pending',
                'equipment_status' => empty($validated['equipment'] ?? []) ? 'approved' : 'pending',
                'supply_office_review_status' => 'pending',
                'priority' => $isUrgentRequest ? 'institutional' : 'regular',
                'requested_priority' => $isUrgentRequest ? 'institutional' : null,
                'requested_is_emergency' => $validated['is_emergency'] ?? false,
                'is_emergency' => $validated['is_emergency'] ?? false,
                'emergency_justification' => $validated['emergency_justification'] ?? null,
                'document_metadata' => ($validated['is_emergency'] ?? false)
                    ? ['urgent_priority' => [
                        'office' => $validated['emergency_office'] ?? null,
                        'recorded_at' => now()->toDateTimeString(),
                    ]]
                    : [],
            ]);

            if (\Illuminate\Support\Facades\Schema::hasColumn('request_venues', 'activity_type')) {
                foreach ($validated['venue'] ?? [] as $apiVenueName) {
                    $fr->requestVenues()->where('name', $apiVenueName)->update(
                        \App\Support\VenueRules::activityFields($apiVenueName, $validated['activity_type'] ?? null, $validated['activity_type_detail'] ?? null)
                    );
                }
            }

            $fr->addHistory('submitted', 'Request submitted via API by ' . $user->name, $user->id);

            // B: an outsider's request is an inquiry that IGP reviews first.
            if ($user->isOutsider() && \Illuminate\Support\Facades\Schema::hasColumn('facility_requests', 'outsider_stage')) {
                $fr->forceFill(['outsider_stage' => 'submitted'])->save();
                $fr->addHistory('outsider_inquiry_submitted', 'Reservation inquiry submitted by ' . $user->name . '. Waiting for IGP review.', $user->id);
            }

            DB::commit();

            // Determine custodians (equipment + venue custodians) and fire event for broadcasting
            $equipmentCustodianIds = $fr->getAssignedEquipmentCustodianIds();

            $venueCustodianIds = \App\Models\Venue::whereIn('name', $fr->venue ?? [])->
                pluck('custodian_id')
                ->filter()
                ->unique()
                ->toArray();

            $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));

            \App\Events\RequestCreated::dispatch($fr->id, $fr->control_number, $user->name, $fr->requested_by_id, $custodianIds);

            return response()->json([
                'success' => true,
                'request' => $fr,
                'message' => 'Facility request created successfully.'
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            if ($user && ($duplicate = FacilityRequest::findBySubmissionToken((int) $user->id, $submissionToken))) {
                return response()->json([
                    'success' => true,
                    'request' => $duplicate,
                    'message' => 'This request was already submitted; it was not created again.',
                ], 200);
            }
            Log::error('FacilityRequestApiController@store failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'success' => false,
                'error' => 'Failed to create request.'
            ], 500);
        }
    }

    public function show(FacilityRequest $facilityRequest)
    {
        $this->authorize('view', $facilityRequest);

        $user = Auth::user();
        if ($user->isCustodian()) {
            $requestor = $facilityRequest->requester;
            $requestorType = $requestor?->requestor_type;
            $requestContext = $facilityRequest->request_context;
            $requestorDetails = [
                'name' => $requestor?->name,
                'type' => $requestorType,
            ];

            if (in_array($requestorType, ['student', 'student_organization', 'faculty', 'staff'], true)) {
                $requestorDetails['department'] = $facilityRequest->department;
            }

            if (in_array($requestorType, ['faculty', 'staff'], true)) {
                $requestorDetails['position'] = $requestor?->position;
            }

            if (
                $requestorType === 'outsider'
                || $requestContext === 'outside_organization'
                || $requestContext === 'student_organization'
            ) {
                $requestorDetails['organization'] = $facilityRequest->organization_name;
            }

            if ($requestorType === 'outsider') {
                $requestorDetails['organization_type'] = $requestor?->organization_type;
            }

            $assignedVenues = $user->isCustodianVenue()
                ? $user->venues()->pluck('name')->map(fn (string $name): string => mb_strtolower($name))->all()
                : [];
            $venueNames = array_values(array_filter(
                $facilityRequest->getVenueNames(),
                fn (string $name): bool => in_array(mb_strtolower($name), $assignedVenues, true)
            ));
            $assignedEquipment = array_map(
                'mb_strtolower',
                array_keys($facilityRequest->getAssignedEquipmentForCustodian($user->id))
            );
            $equipmentQuantities = array_filter(
                $facilityRequest->getEquipmentQuantities(),
                fn ($quantity, $name): bool => in_array(mb_strtolower((string) $name), $assignedEquipment, true),
                ARRAY_FILTER_USE_BOTH
            );

            return response()->json([
                'id' => $facilityRequest->id,
                'control_number' => $facilityRequest->control_number,
                'name_of_activity' => $facilityRequest->name_of_activity,
                'start_date' => $facilityRequest->start_date?->toDateString(),
                'end_date' => $facilityRequest->end_date?->toDateString(),
                'start_time' => $facilityRequest->start_time,
                'end_time' => $facilityRequest->end_time,
                'venue' => $venueNames,
                'expected_participants' => $facilityRequest->expected_participants,
                'department' => $facilityRequest->department,
                'request_context' => $requestContext,
                'requestor' => $requestorDetails,
                'equipment_quantities' => $equipmentQuantities,
                'status' => $facilityRequest->status,
                'venue_status' => $user->isCustodianVenue() ? $facilityRequest->venue_status : null,
                'equipment_status' => $user->isCustodianEquipment() ? $facilityRequest->equipment_status : null,
                'supply_office_review_status' => $facilityRequest->supply_office_review_status,
            ]);
        }

        return response()->json($facilityRequest->load(['user', 'histories']));
    }

    public function update(Request $request, FacilityRequest $facilityRequest)
    {
        $this->authorize('update', $facilityRequest);

        return response()->json([
            'success' => false,
            'error' => 'Updating facility requests through this API is not supported. Use the requestor reschedule workflow.',
        ], 501);
    }

    public function destroy(FacilityRequest $facilityRequest)
    {
        return $this->cancel(request(), $facilityRequest);
    }

    public function approve(Request $request, FacilityRequest $facilityRequest)
    {
        $this->authorize('approve', $facilityRequest);

        $user = Auth::user();
        if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
            return response()->json([
                'success' => false,
                'error' => 'A suggested schedule is awaiting responses. Custodian actions are paused until it is answered.',
            ], 409);
        }
        $approvalType = $request->validate([
            'type' => ['required', 'in:venue,equipment'],
        ])['type'];

        $this->authorize('approve' . ucfirst($approvalType), $facilityRequest);
        if ($cutoff = \App\Support\ApprovalCutoff::reason($facilityRequest)) {
            return response()->json(['success' => false, 'error' => $cutoff], 422);
        }

        DB::beginTransaction();

        try {
            $this->availabilityService->lockResourcesForFacilityRequests($facilityRequest);
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $statusColumn = $approvalType . '_status';
            if ($facilityRequest->status !== 'pending' || $facilityRequest->{$statusColumn} !== 'pending') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'error' => ucfirst($approvalType) . ' has already been processed for this request.',
                ], 409);
            }
            if ($approvalType === 'venue'
                && $facilityRequest->supply_office_review_status !== 'pending') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'error' => 'Facility availability must be confirmed before the Supply Office review.',
                ], 409);
            }
            if ($approvalType === 'equipment'
                && $facilityRequest->supply_office_review_status !== 'confirmed') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'error' => 'The facility custodian and Supply Office must confirm availability before equipment review begins.',
                ], 409);
            }

            $conflictMessage = $this->availabilityService->checkFacilityRequest($facilityRequest, $facilityRequest->id);
            if ($conflictMessage) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'error' => $conflictMessage,
                ], 422);
            }

            if ($approvalType === 'venue') {
                $facilityRequest->venue_status = 'approved';
                $facilityRequest->recordApprovalSignature('venue', $user);
            } elseif ($approvalType === 'equipment') {
                $facilityRequest->setCustodianEquipmentStatus($user->id, 'approved');
                $facilityRequest->recomputeEquipmentStatus();
                $facilityRequest->recordApprovalSignature('equipment', $user);

                // Reserve equipment quantities
                $quantities = $facilityRequest->getEquipmentQuantities();
                if ($facilityRequest->equipment_status === 'approved' && !empty($quantities)) {
                    foreach ($quantities as $itemName => $qty) {
                        $eq = Equipment::whereRaw('LOWER(name) = ?', [strtolower($itemName)])
                            ->lockForUpdate()
                            ->first();
                        if (!$eq || $eq->quantity_available < $qty) {
                            DB::rollBack();

                            return response()->json([
                                'success' => false,
                                'error' => "Insufficient inventory for '{$itemName}'. Please refresh availability before approving.",
                            ], 422);
                        }

                        $eq->decrement('quantity_available', $qty);
                    }
                }
            }

            $facilityRequest->save();
            $facilityRequest->addHistory('approved', ucfirst($approvalType) . ' approved by ' . $user->name, $user->id);

            DB::commit();

            // Determine custodians for this request
            $equipmentCustodianIds = $facilityRequest->getAssignedEquipmentCustodianIds();
            $venueCustodianIds = \App\Models\Venue::whereIn('name', $facilityRequest->venue ?? [])->pluck('custodian_id')->filter()->unique()->toArray();
            $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));

            \App\Events\RequestApproved::dispatch($facilityRequest->id, $facilityRequest->control_number, $approvalType, $user->name, $facilityRequest->requested_by_id, $custodianIds);

            return response()->json([
                'success' => true,
                'message' => ucfirst($approvalType) . ' approved successfully.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'error' => 'Failed to approve request.'
            ], 500);
        }
    }

    public function reject(Request $request, FacilityRequest $facilityRequest)
    {
        $this->authorize('reject', $facilityRequest);

        $user = Auth::user();
        if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
            return response()->json([
                'success' => false,
                'error' => 'A suggested schedule is awaiting responses. Custodian actions are paused until it is answered.',
            ], 409);
        }
        $reason = $request->input('reason', '');
        $rejectionType = $request->validate([
            'type' => ['required', 'in:venue,equipment'],
            'reason' => ['required_if:type,venue', 'nullable', 'string', 'max:1000'],
        ])['type'];
        $reason = trim((string) $reason);

        $this->authorize('reject' . ucfirst($rejectionType), $facilityRequest);
        if ($rejectionType === 'venue'
            && $facilityRequest->supply_office_review_status !== 'pending') {
            return response()->json([
                'success' => false,
                'error' => 'Facility availability can only be confirmed before the Supply Office review.',
            ], 409);
        }
        if ($rejectionType === 'venue' && $facilityRequest->venue_status !== 'pending') {
            return response()->json([
                'success' => false,
                'error' => 'Facility availability has already been reviewed.',
            ], 409);
        }
        if ($rejectionType === 'equipment'
            && $facilityRequest->supply_office_review_status !== 'confirmed') {
            return response()->json([
                'success' => false,
                'error' => 'The facility custodian and Supply Office must confirm availability before equipment review begins.',
            ], 409);
        }

        DB::beginTransaction();

        try {
            if ($rejectionType === 'venue') {
                $facilityRequest->venue_status = 'needs_reschedule';
                $facilityRequest->venue_notes = $reason;
                $facilityRequest->status = 'pending';
                $facilityRequest->supply_office_review_status = 'pending';
            } elseif ($rejectionType === 'equipment') {
                $facilityRequest->equipment_status = 'rejected';
                $facilityRequest->equipment_notes = $reason;
                $facilityRequest->status = 'rejected';
            }

            $facilityRequest->save();

            $facilityRequest->addHistory(
                $rejectionType === 'venue' ? 'venue_availability_unavailable' : 'rejected',
                ($rejectionType === 'venue' ? 'Facility availability marked unavailable by ' : 'Equipment rejected by ')
                    . $user->name . ': ' . $reason,
                $user->id
            );

            DB::commit();

            // Determine custodians for this request
            $equipmentCustodianIds = $facilityRequest->getAssignedEquipmentCustodianIds();
            $venueCustodianIds = \App\Models\Venue::whereIn('name', $facilityRequest->venue ?? [])->pluck('custodian_id')->filter()->unique()->toArray();
            $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));

            \App\Events\RequestRejected::dispatch($facilityRequest->id, $facilityRequest->control_number, $rejectionType, $reason, $user->name, $facilityRequest->requested_by_id, $custodianIds);

            if ($rejectionType === 'venue') {
                $message = new RequestStatusChanged(
                    $facilityRequest->fresh(),
                    'venue_availability_unavailable',
                    $reason,
                    $user->name
                );
                $requester = $facilityRequest->requester;
                if ($requester) {
                    $requester->notify($message);
                }
                Notification::send(
                    User::query()->whereIn('role', ['admin', 'supply_office'])->get(),
                    $message
                );
            }

            return response()->json([
                'success' => true,
                'message' => ucfirst($rejectionType) . ' rejected successfully.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'error' => 'Failed to reject request.'
            ], 500);
        }
    }

    public function cancel(Request $request, FacilityRequest $facilityRequest)
    {
        $this->authorize('delete', $facilityRequest);
        $user = Auth::user();
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $facilityRequest->start_date || $facilityRequest->start_date->toDateString() <= now()->toDateString()) {
            return response()->json([
                'success' => false,
                'error' => 'Cancellation must be requested no later than the calendar day before the reservation.',
            ], 422);
        }

        $approvedCancellation = DB::transaction(function () use ($facilityRequest, $user, $validated): bool {
            $lockedRequest = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            if (! in_array($lockedRequest->status, ['pending', 'approved'], true)) {
                abort(409, 'Only pending or approved reservations can be cancelled.');
            }
            if ($lockedRequest->cancellation_status === 'pending') {
                abort(409, 'A cancellation request is already awaiting Supply Office confirmation.');
            }

            if ($lockedRequest->status === 'approved') {
                $lockedRequest->update([
                    'cancellation_status' => 'pending',
                    'cancellation_requested_by_id' => $user->getKey(),
                    'cancellation_requested_at' => now(),
                    'cancellation_notes' => trim((string) ($validated['reason'] ?? '')) ?: null,
                ]);
                $lockedRequest->addHistory(
                    'cancellation_requested',
                    'Cancellation requested by ' . $user->name . '. Supply Office confirmation is required.',
                    $user->getKey()
                );

                return true;
            }

            if ($lockedRequest->equipment_status === 'approved') {
                foreach ($lockedRequest->getEquipmentQuantities() as $itemName => $quantity) {
                    $equipment = Equipment::whereRaw('LOWER(name) = ?', [mb_strtolower($itemName)])
                        ->lockForUpdate()
                        ->first();
                    if ($equipment) {
                        $equipment->quantity_available = min(
                            $equipment->quantity,
                            $equipment->quantity_available + (int) $quantity
                        );
                        $equipment->save();
                    }
                }
            }

            $lockedRequest->update([
                'status' => 'cancelled',
                'venue_status' => 'cancelled',
                'equipment_status' => 'cancelled',
                'cancellation_status' => 'confirmed',
                'cancellation_requested_by_id' => $user->getKey(),
                'cancellation_requested_at' => now(),
                'cancellation_reviewed_by_id' => $user->getKey(),
                'cancellation_reviewed_at' => now(),
                'cancellation_notes' => trim((string) ($validated['reason'] ?? '')) ?: null,
            ]);
            $lockedRequest->addHistory('cancelled', 'Pending request cancelled by ' . $user->name . '.', $user->getKey());

            return false;
        });

        $recipientIds = Venue::query()->whereIn('name', $facilityRequest->getVenueNames())
            ->pluck('custodian_id')
            ->merge($facilityRequest->getAssignedEquipmentCustodianIds())
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique();
        $recipients = User::query()->whereIn('id', $recipientIds)->get();
        $recipients->push($user);
        if ($approvedCancellation) {
            $recipients = $recipients->merge(User::query()->withAnyRole(['admin', 'supply_office'])->get());
        }
        $message = $approvedCancellation
            ? 'Cancellation requested. The approved reservation remains active until the Supply Office confirms it.'
            : 'Pending reservation cancelled by ' . $user->name . '.';
        Notification::send(
            $recipients->unique('id')->values(),
            new RequestStatusChanged($facilityRequest->fresh(), $approvedCancellation ? 'cancellation_requested' : 'request_cancelled', $message, $user->name)
        );

        return response()->json([
            'success' => true,
            'message' => $message,
            'cancellation_status' => $approvedCancellation ? 'pending' : 'confirmed',
        ]);
    }

    public function returnEquipment(Request $request, FacilityRequest $facilityRequest)
    {
        $this->authorize('returnEquipment', $facilityRequest);

        $user = Auth::user();
        $validated = $request->validate([
            'returned_items' => ['nullable', 'array'],
            'returned_items.*' => ['integer', 'min:0'],
            'damaged_quantity' => ['nullable', 'array'],
            'damaged_quantity.*' => ['integer', 'min:0'],
            'missing_quantity' => ['nullable', 'array'],
            'missing_quantity.*' => ['integer', 'min:0'],
            'damage_remarks' => ['nullable', 'array'],
            'damage_remarks.*' => ['nullable', 'string', 'max:500'],
            'missing_remarks' => ['nullable', 'array'],
            'missing_remarks.*' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::beginTransaction();

        try {
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($facilityRequest->equipment_returned_status, ['returned', 'fulfilled'], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'error' => 'Equipment has already been recorded as returned for this request.',
                ], 409);
            }

            if ($facilityRequest->status !== 'approved' || $facilityRequest->equipment_status !== 'approved') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'error' => 'Equipment can only be returned for approved requests.',
                ], 422);
            }

            $facilityRequest->markEquipmentReturned(
                $user->id,
                $validated['returned_items'] ?? [],
                $validated['notes'] ?? null,
                $validated['damaged_quantity'] ?? [],
                $validated['missing_quantity'] ?? [],
                $validated['damage_remarks'] ?? [],
                $validated['missing_remarks'] ?? []
            );

            DB::commit();

            // Determine custodians for this request
            $equipmentCustodianIds = $facilityRequest->getAssignedEquipmentCustodianIds();
            $venueCustodianIds = \App\Models\Venue::whereIn('name', $facilityRequest->venue ?? [])->pluck('custodian_id')->filter()->unique()->toArray();
            $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));

            \App\Events\EquipmentReturned::dispatch($facilityRequest->id, $facilityRequest->control_number, $user->name, $facilityRequest->requested_by_id, $custodianIds);

            return response()->json([
                'success' => true,
                'message' => 'Equipment returned successfully.'
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            if (! $e instanceof \InvalidArgumentException) {
                Log::error('FacilityRequestApiController@returnEquipment failed.', [
                    'facility_request_id' => $facilityRequest->id,
                    'exception' => $e,
                ]);
            }

            return response()->json([
                'success' => false,
                'error' => $e instanceof \InvalidArgumentException
                    ? $e->getMessage()
                    : 'Failed to record equipment return.',
            ], $e instanceof \InvalidArgumentException ? 422 : 500);
        }
    }

    public function equipmentAvailability(Request $request)
    {
        $date = $request->input('date');
        $venue = $request->input('venue', []);

        $equipment = Equipment::where('is_active', true)->get();

        $result = [];
        foreach ($equipment as $eq) {
            $outstandingQuantity = 0;

            if ($date) {
                                // Include approved and pending (non-rejected) requests when computing outstanding quantities for date
                                $approvedRequests = FacilityRequest::where(function($q) {
                                                $q->where('status', 'approved')
                                                    ->orWhere(function($q2) {
                                                            $q2->where('status', 'pending')
                                                                 ->where('venue_status', '!=', 'rejected')
                                                                 ->where('equipment_status', '!=', 'rejected');
                                                    });
                                        })
                                        ->where(function($q) {
                                                $q->where('equipment_returned_status', '!=', 'returned')
                                                    ->where('equipment_returned_status', '!=', 'overdue');
                                        })
                                        ->where('start_date', '<=', $date)
                                        ->where('end_date', '>=', $date)
                                        ->get();

                foreach ($approvedRequests as $req) {
                    $reqQuantities = $req->getInventoryOutstandingQuantities();
                    if (!empty($reqQuantities) && isset($reqQuantities[$eq->name])) {
                        $outstandingQuantity += (int) $reqQuantities[$eq->name];
                    } elseif (!empty($req->getEquipmentItems())) {
                        if (in_array($eq->name, $req->getEquipmentItems(), true)) {
                            $outstandingQuantity += 1;
                        }
                    }
                }
            }

            $available = max(0, $eq->quantity - $outstandingQuantity);
            $result[] = [
                'name' => $eq->name,
                'total' => $eq->quantity,
                'available' => $available,
                'custodian_id' => $eq->custodian_id,
            ];
        }

        return response()->json($result);
    }

    public function venueAvailability(Request $request)
    {
        $date = $request->input('date');
        $time = $request->input('time');

        if (!$date || !$time) {
            return response()->json(['error' => 'Date and time required'], 400);
        }

        $venues = Venue::where('is_active', true)->get();
        $result = [];

        foreach ($venues as $venue) {
            $conflicts = FacilityRequest::query()
                ->where(fn ($query) => $query->matchesVenue($venue->name))
                ->where(function($query) {
                    $query->where(function($approvedQuery) {
                        $approvedQuery->where('status', 'approved')
                                      ->where('equipment_returned_status', '!=', 'returned');
                    })
                    ->orWhere(function($pendingQuery) {
                        $pendingQuery->where('status', 'pending')
                                     ->where('venue_status', '!=', 'rejected')
                                     ->where('equipment_status', '!=', 'rejected');
                    });
                })
                ->where('start_date', '<=', $date)
                ->where('end_date', '>=', $date)
                ->where('start_time', '<=', $time)
                ->where('end_time', '>=', $time)
                ->exists();

            $result[] = [
                'name' => $venue->name,
                'available' => !$conflicts,
                'capacity' => $venue->capacity,
                'custodian_id' => $venue->custodian_id,
            ];
        }

        return response()->json($result);
    }
}
