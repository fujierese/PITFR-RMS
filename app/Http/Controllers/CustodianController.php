<?php
namespace App\Http\Controllers;

use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use App\Http\Controllers\Concerns\ManagesAccountSettings;
use Illuminate\Support\Facades\Log;

class CustodianController extends Controller
{
    use ManagesAccountSettings;

    public function index(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $custodianType = $user->custodianType()
            ?? ($user->venues()->exists() ? 'venue' : ($user->equipmentItems()->exists() ? 'equipment' : 'venue'));
        $assignedVenueNames = Venue::where('custodian_id', $user->id)->pluck('name')->all();
        $assignedEquipmentNames = Equipment::where(function ($query) use ($user): void {
            $query->where('custodian_id', $user->id)
                ->orWhereJsonContains('authorized_custodian_ids', (string) $user->id)
                ->orWhereJsonContains('authorized_custodian_ids', (int) $user->id);
        })->pluck('name')->all();

        $allRequests = $this->getRequestsForCustodian($custodianType, $user->id);

        if ($custodianType === 'equipment') {
            // ✅ Set per-custodian status on each request for blade use
            $allRequests->each(function ($r) use ($user) {
                $r->custodian_status = $r->status === 'cancelled'
                    ? 'cancelled'
                    : $r->effectiveCustodianEquipmentStatus((int) $user->id);
            });
        } else {
            $allRequests->each(function ($r) {
                if ($r->status === 'cancelled') {
                    $r->venue_status = 'cancelled';
                }
            });
        }

        $stats = [
            'total' => $allRequests->count(),
            'pending' => $custodianType === 'equipment'
                ? $allRequests->where('custodian_status', 'pending')->count()
                : $allRequests->whereIn('id', \App\Support\ReservationQueues::for($user)['pending'])->count(),
            'approved' => $custodianType === 'equipment'
                ? $allRequests->where('custodian_status', 'approved')->count()
                : $allRequests->where($custodianType . '_status', 'approved')->count(),
        ];
        // DEC15-002: a venue custodian's "waiting for review" is their own Pending list, so a
        // venue they already confirmed (or one with the Supply Office) is not counted again.
        $venuePendingIds = $custodianType === 'equipment' ? [] : \App\Support\ReservationQueues::for($user)['pending'];
        $reviewRequiredRequests = $allRequests->filter(fn ($requestItem) => $requestItem->status === 'pending'
            && ($custodianType === 'equipment'
                ? $requestItem->custodian_status === 'pending'
                : in_array($requestItem->id, $venuePendingIds, true)));
        $reviewRequiredCount = $reviewRequiredRequests->count();
        $reviewRequiredRequests = $reviewRequiredRequests
            ->sortBy(fn ($requestItem) => $requestItem->getRequestedStartDateTime()->timestamp)
            ->take(5)
            ->values();

        $today = now()->toDateString();
        $upcomingReservations = $allRequests->filter(fn ($requestItem) => $requestItem->status === 'approved'
            && $requestItem->getRequestedEndDateTime()->gte(now()))
            ->sortBy(fn ($requestItem) => $requestItem->getRequestedStartDateTime()->timestamp)
            ->take(5)
            ->values();
        $equipmentReturnsPending = $custodianType === 'equipment'
            ? $allRequests->filter(fn ($requestItem) => $requestItem->getReservationLifecycleState() === 'equipment_return_pending')
                ->sortBy(fn ($requestItem) => $requestItem->getRequestedEndDateTime()->timestamp)
                ->values()
            : collect();
        $pastRequests = $allRequests->filter(function ($request) use ($today) {
            $schedule = $request->reservationSchedule;
            $start = $schedule ? $schedule->start_datetime : $request->start_date;
            return $start && $start->toDateString() < $today;
        });

        $filter = $request->get('filter', 'all');
        $search = trim((string) $request->get('search', ''));
        $venueFilter = trim((string) $request->get('venue', ''));
        $sort = $request->get('sort', 'oldest') === 'latest' ? 'latest' : 'oldest';
        $dateFrom = $request->get('date_from', '');
        $dateTo = $request->get('date_to', '');

        $requestVenueOptions = $allRequests
            ->flatMap(fn ($requestItem) => $requestItem->getVenueNames())
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $requests = $allRequests->filter(function ($requestItem) use ($search, $venueFilter, $dateFrom, $dateTo) {
            // Additional Enhancements, search: shared rule over the custodian's own assigned requests.
            if (! \App\Support\RequestSearch::matches($requestItem, $search)) {
                return false;
            }

            $venueNames = implode(', ', $requestItem->getVenueNames());
            if ($venueFilter !== '' && stripos($venueNames, $venueFilter) === false) {
                return false;
            }

            $requestDate = $requestItem->start_date?->toDateString();
            if ($dateFrom !== '' && (!$requestDate || $requestDate < $dateFrom)) {
                return false;
            }
            if ($dateTo !== '' && (!$requestDate || $requestDate > $dateTo)) {
                return false;
            }

            return true;
        });

        // FIX-02: Pending / For Rescheduling / For Revision / Confirmed, only for this
        // custodian's own venues and equipment (old links: approved = confirmed).
        $filter = $filter === 'approved' ? 'confirmed' : $filter;
        if (in_array($filter, ['pending', 'rescheduling', 'revision', 'confirmed'], true)) {
            $queueIds = \App\Support\ReservationQueues::for($user)[$filter];
            $requests = $requests->filter(fn ($r) => in_array($r->id, $queueIds, true));
        } elseif ($filter !== 'all') {
            $requests = $requests->filter(fn ($r) => ($custodianType === 'equipment' ? $r->custodian_status : $r->{$custodianType . '_status'}) === $filter);
        }

        if ($sort === 'oldest') {
            $requests = $requests->sortBy([['start_date', 'asc'], ['start_time', 'asc'], ['created_at', 'asc']]);
        } else {
            $requests = $requests->sortBy([['start_date', 'desc'], ['start_time', 'desc'], ['created_at', 'desc']]);
        }

        $reviewRequest = $request->has('review')
            ? FacilityRequest::find($request->review)
            : null;

        $viewData = [
            'user'               => $user,
            'custodianType'      => $custodianType,
            'assignedVenueNames' => $assignedVenueNames,
            'assignedEquipmentNames' => $assignedEquipmentNames,
            'requests'           => $requests,
            'allRequests'        => $allRequests,
            'reviewRequiredRequests' => $reviewRequiredRequests,
            'reviewRequiredCount' => $reviewRequiredCount,
            'upcomingReservations' => $upcomingReservations,
            'equipmentReturnsPending' => $equipmentReturnsPending,
            'pastRequests'       => $pastRequests,
            'filter'             => $filter,
            'reviewRequest'      => $reviewRequest,
            'stats'              => $stats,
            'search'             => $search,
            'venueFilter'        => $venueFilter,
            'sort'               => $sort,
            'dateFrom'           => $dateFrom,
            'dateTo'             => $dateTo,
            'requestVenueOptions' => $requestVenueOptions,
        ];

        $hasRequestListQuery = $request->hasAny(['filter', 'search', 'venue', 'sort', 'date_from', 'date_to']);

        return view($hasRequestListQuery ? 'custodian.index' : 'custodian.dashboard', $viewData);
    }

    public function settings(Request $request)
    {
        $user = Auth::user();

        return view('custodian.settings', [
            'user' => $user,
            'custodianType' => $user->custodianType() ?? 'venue',
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'surname' => ['nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'department' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:255'],
        ]);

        $user->fill($validated + [
            'name' => User::formatFullName(
                $validated['surname'] ?? null,
                $validated['first_name'] ?? null,
                $validated['middle_name'] ?? null,
                $validated['suffix'] ?? null,
            ),
        ]);
        $user->save();

        return redirect()->route('custodian.settings')->with('success', 'Profile updated successfully.');
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ]);

        $user = Auth::user();
        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $user->password = Hash::make($request->password);
        $user->save();
        $user->tokens()->delete();
        $this->notifyPasswordChanged($user);

        return redirect()->route('custodian.settings')->with('success', 'Password updated successfully.');
    }

    public function updateNotificationPreferences(Request $request)
    {
        return $this->saveNotificationPreferences($request, 'custodian.settings');
    }

    public function updateSignature(Request $request)
    {
        return $this->saveSignature($request, 'custodian.settings');
    }

    public function update(Request $request)
    {
        /** @var \App\Models\User $user */
        $user          = Auth::user();
        $custodianType = $user->custodianType();

        $validated = $request->validate([
            'id'     => 'required|integer|exists:facility_requests,id',
            'action' => 'required|in:approve,reject,return',
            'notes'  => [
                $custodianType === 'venue' && $request->input('action') === 'reject' ? 'required' : 'nullable',
                'string',
                'max:1000',
            ],
            'equipment' => 'nullable|array',
            'equipment.*' => 'integer|min:0',
            'damaged_quantity' => 'nullable|array',
            'damaged_quantity.*' => 'integer|min:0',
            'missing_quantity' => 'nullable|array',
            'missing_quantity.*' => 'integer|min:0',
            'damage_remarks' => 'nullable|array',
            'damage_remarks.*' => 'nullable|string|max:500',
            'missing_remarks' => 'nullable|array',
            'missing_remarks.*' => 'nullable|string|max:500',
        ]);
        if ($validated['action'] === 'approve'
            && ($cutoff = \App\Support\ApprovalCutoff::reason(FacilityRequest::findOrFail($validated['id'])))) {
            return back()->withErrors(['action' => $cutoff]);
        }
        if ($custodianType === 'equipment' && $validated['action'] === 'reject') {
            // Additional Enhancements, part 1: declining equipment needs a reason. It only
            // records this custodian's decision; the reservation status is not changed.
            $reason = $request->validate([
                'decline_reason' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Support\EquipmentCustodianDecision::DECLINE_REASONS))],
            ], ['decline_reason.required' => 'Choose why the equipment cannot be provided.'])['decline_reason'];
            $validated['notes'] = \App\Support\EquipmentCustodianDecision::declineReasonLabel($reason)
                . (trim((string) ($validated['notes'] ?? '')) !== '' ? '. Remarks: ' . trim((string) $validated['notes']) : '');
        }

        DB::beginTransaction();

        try {
            $fr = FacilityRequest::whereKey($validated['id'])->lockForUpdate()->first();
            if (! $fr) {
                DB::rollBack();
                return redirect()->back()->withErrors(['id' => 'Request not found.']);
            }

            // ─── RETURN ACTION ───────────────────────────────────────────────
            if ($validated['action'] === 'return') {
                $this->authorize('returnEquipment', $fr);

                if ($custodianType !== 'equipment') {
                    DB::rollBack();
                    return back()->withErrors(['error' => 'Only equipment custodians can process returns.']);
                }

                $custodianEquipment = $fr->equipmentForCustodian($user->id);
                if (empty($custodianEquipment)) {
                    DB::rollBack();
                    return back()->withErrors(['error' => 'You are not assigned to any equipment in this request.']);
                }

                $fr->markEquipmentReturned(
                    $user->id,
                    $validated['equipment'] ?? [],
                    $validated['notes'] ?? null,
                    $validated['damaged_quantity'] ?? [],
                    $validated['missing_quantity'] ?? [],
                    $validated['damage_remarks'] ?? [],
                    $validated['missing_remarks'] ?? []
                );

                DB::commit();

                $frId = $fr->id;
                $frControlNumber = $fr->control_number;
                $frRequestedById = $fr->requested_by_id;
                $frVenue = $fr->venue ?? [];

                $equipmentCustodianIds = $fr->getAssignedEquipmentCustodianIds();
                $venueCustodianIds = \App\Models\Venue::whereIn('name', $frVenue)->pluck('custodian_id')->filter()->unique()->toArray();
                $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));

                \App\Events\EquipmentReturned::dispatch($frId, $frControlNumber, $user->name, $frRequestedById, $custodianIds);

                try {
                    $refreshedFr = FacilityRequest::find($frId);
                    if ($refreshedFr) {
                        $notifiedUsers = collect();
                        $requester = \App\Models\User::find($frRequestedById);
                        if ($requester) {
                            $notifiedUsers->push($requester);
                        }

                        foreach (array_unique(array_filter(array_merge($equipmentCustodianIds, $venueCustodianIds))) as $custodianId) {
                            $custodianUser = \App\Models\User::find($custodianId);
                            if ($custodianUser) {
                                $notifiedUsers->push($custodianUser);
                            }
                        }

                        foreach ($notifiedUsers->unique('id')->values() as $targetUser) {
                            $targetUser->notify(new \App\Notifications\RequestStatusChanged(
                                $refreshedFr,
                                'equipment_returned',
                                $validated['notes'] ?? 'Equipment return recorded and inventory adjusted.'
                            ));
                        }
                    }
                } catch (\Throwable $notificationError) {
                    Log::warning('Equipment return notification failed for request ' . $frId . ': ' . $notificationError->getMessage());
                }

                return redirect()->route('custodian.index')
                                 ->with('success', 'Equipment return recorded successfully.');
            }

            $this->authorize($validated['action'] === 'approve' ? 'approve' : 'reject', $fr);

            if ($fr->isAwaitingIgpReview()) {
                DB::rollBack();
                return back()->withErrors(['action' => 'This outsider inquiry is still with IGP. It reaches the facility custodian once IGP forwards it.']);
            }

            // ─── APPROVE / REJECT ACTION ─────────────────────────────────────
            if ($fr->revisionHistories()->where('status', 'pending')->exists()) {
                DB::rollBack();
                return back()->withErrors(['action' => 'A suggested schedule is awaiting responses. Custodian availability actions are paused until it is answered.']);
            }
            if ($custodianType === 'equipment' && $fr->supply_office_review_status !== 'confirmed') {
                DB::rollBack();
                return back()->withErrors(['action' => 'The facility custodian and Supply Office must confirm availability before equipment review begins.']);
            }
            if ($custodianType === 'venue'
                && ($fr->supply_office_review_status !== 'pending' || $fr->venue_status !== 'pending')) {
                DB::rollBack();
                return back()->withErrors(['action' => 'Facility availability can only be confirmed before the Supply Office review.']);
            }
            if ($custodianType === 'venue' && $validated['action'] === 'approve') {
                $availability = app(\App\Services\AvailabilityService::class);
                $availability->lockResourcesForFacilityRequests($fr);
                $conflict = $availability->checkFacilityRequestForReview($fr);
                if ($conflict) {
                    DB::rollBack();
                    return back()->withErrors(['action' => $conflict]);
                }
            }

            $statusField   = $custodianType . '_status';
            $notesField    = $custodianType . '_notes';
            $statusValue   = $validated['action'] === 'approve' ? 'approved' : 'rejected';

            if ($custodianType === 'equipment') {

                // ✅ Guard: prevent acting if this custodian already responded
                $currentStatus = $fr->getCustodianEquipmentStatus($user->id);
                if ($currentStatus !== 'pending') {
                    DB::commit();
                    return redirect()->route('custodian.index')
                                     ->with('info', 'You have already responded to this request.');
                }

                // ✅ Guard: check custodian has assigned equipment in this request
                $myEquipment = $fr->getAssignedEquipmentForCustodian($user->id);
                if (empty($myEquipment)) {
                    DB::commit();
                    return redirect()->route('custodian.index')
                                     ->with('error', 'You have no assigned equipment in this request.');
                }

                $wasEquipmentPreviouslyApproved = $fr->equipment_status === 'approved';

                // Set this custodian's individual status
                $fr->setCustodianEquipmentStatus($user->id, $statusValue);
                $fr->recomputeEquipmentStatus();
                $fr->refresh();

                if ($statusValue === 'approved') {
                    $fr->recordApprovalSignature('equipment', $user);
                    $fr->save();
                }

                // ✅ Deduct quantity ONLY when ALL custodians have approved (full approval)
                if (!$wasEquipmentPreviouslyApproved && $fr->equipment_status === 'approved') {
                    $quantities = $fr->getEquipmentQuantities();
                    if (empty($quantities) && !empty($fr->getEquipmentItems())) {
                        $quantities = array_fill_keys($fr->getEquipmentItems(), 1);
                    }

                    foreach ($quantities as $itemName => $qty) {
                        $eq = \App\Models\Equipment::whereRaw('LOWER(name) = ?', [strtolower($itemName)])->lockForUpdate()->first();
                        if ($eq) {
                            if ($eq->quantity_available < $qty) {
                                DB::rollBack();
                                return back()->withErrors(['equipment' => "Insufficient inventory for '{$itemName}'. Please refresh availability before approving."]);
                            }
                            $eq->reserve((int) $qty);
                        }
                    }
                }

                $fr->update([
                    $notesField => $validated['notes'] ?? '',
                ]);

                // ✅ Track if equipment status transitioned to approved
                $equipmentStatusChanged = !$wasEquipmentPreviouslyApproved && $fr->equipment_status === 'approved';

            } else {
                // Venue confirmation is the availability check, not a reservation approval.
                $originalVenueStatus = $fr->{$statusField};
                
                if ($originalVenueStatus === $statusValue) {
                    DB::commit();
                    return redirect()->route('custodian.index')
                        ->with('info', 'This request already has the selected ' . $custodianType . ' status.');
                }

                if ($statusValue === 'rejected') {
                    $fr->update([
                        'status' => 'pending',
                        $statusField => 'needs_reschedule',
                        'supply_office_review_status' => 'pending',
                        $notesField => trim((string) ($validated['notes'] ?? '')),
                    ]);
                } else {
                    $fr->update([
                        $statusField => $statusValue,
                        $notesField => $validated['notes'] ?? '',
                    ]);
                }

                if ($statusValue === 'approved') {
                    $fr->recordApprovalSignature('venue', $user);
                    $fr->save();
                }
            }

            $historyAction = $custodianType === 'venue' && $statusValue === 'rejected'
                ? 'venue_availability_unavailable'
                : $statusField . '_' . $statusValue;
            if ($fr->histories()->where('action', $historyAction)->where('user_id', $user->id)->exists()) {
                DB::commit();
                return redirect()->route('custodian.index')
                    ->with('info', 'This decision has already been recorded.');
            }

            $fr->addHistory(
                $historyAction,
                $custodianType === 'venue'
                    ? 'Facility availability ' . ($statusValue === 'approved' ? 'confirmed' : 'marked unavailable; Supply Office coordination is required') . ' by ' . $user->name
                    : 'Equipment custodian ' . $user->name . ' ' . $statusValue . ' the request',
                $user->id
            );

            DB::commit();

            // B: a custodian's endorsement or non-endorsement of an outsider inquiry goes to
            // the Supply Office (final authority); IGP and the outsider are kept informed.
            if ($custodianType === 'venue' && $fr->isOutsiderInquiry()) {
                $fresh = $fr->fresh();
                $endorsed = $statusValue === 'approved';
                $remarks = trim((string) ($validated['notes'] ?? ''));
                $fresh->addHistory(
                    $endorsed ? 'outsider_inquiry_endorsed' : 'outsider_inquiry_not_endorsed',
                    'Facility custodian ' . $user->name . ($endorsed ? ' endorsed the inquiry.' : ' did not endorse the inquiry.') . ($remarks !== '' ? ' Remarks: ' . $remarks : ''),
                    $user->id
                );
                $endorsementNotice = new \App\Notifications\RequestStatusChanged($fresh, $endorsed ? 'outsider_inquiry_endorsed' : 'outsider_inquiry_not_endorsed', $remarks, $user->name);
                Notification::send(
                    User::query()->withAnyRole(['admin', 'supply_office', 'igp'])->get()->unique('id'),
                    $endorsementNotice
                );
                $fresh->requester?->notify(new \App\Notifications\RequestStatusChanged($fresh, 'outsider_inquiry_custodian_reviewed', '', $user->name));
            }

            if ($custodianType === 'venue' && $statusValue === 'rejected' && ! $fr->isOutsiderInquiry()) {
                $reason = trim((string) ($validated['notes'] ?? 'The selected facility is unavailable.'));
                $notification = new \App\Notifications\RequestStatusChanged(
                    $fr,
                    'venue_availability_unavailable',
                    $reason,
                    $user->name
                );
                $fr->requester?->notify(new \App\Notifications\RequestStatusChanged(
                    $fr,
                    'venue_availability_unavailable',
                    $reason,
                    $user->name
                ));
                Notification::send(
                    User::query()->withAnyRole(['admin', 'supply_office'])->get(),
                    $notification
                );
            }

            // Fire Laravel event for broadcasting
            $equipmentCustodianIds = $fr->getAssignedEquipmentCustodianIds();
            $venueCustodianIds = \App\Models\Venue::whereIn('name', $fr->venue ?? [])->pluck('custodian_id')->filter()->unique()->toArray();
            $custodianIds = array_values(array_unique(array_merge($equipmentCustodianIds, $venueCustodianIds)));
            // RequestRejected also takes the reason; passing RequestApproved's arguments put the
            // custodian list where the owner id belongs and crashed the broadcast.
            if ($statusValue === 'approved') {
                \App\Events\RequestApproved::dispatch($fr->id, $fr->control_number, $custodianType, $user->name, $fr->requested_by_id, $custodianIds);
            } else {
                \App\Events\RequestRejected::dispatch($fr->id, $fr->control_number, $custodianType, (string) ($validated['notes'] ?? ''), $user->name, $fr->requested_by_id, $custodianIds);
            }

            // ✅ Only notify if relevant status actually changed
            $shouldNotify = false;
            if ($custodianType === 'equipment' && isset($equipmentStatusChanged) && $equipmentStatusChanged) {
                $shouldNotify = true;
            } elseif ($custodianType === 'venue' && $statusValue === 'approved') {
                $shouldNotify = true;
            }

            // ✅ Don't send notifications at custodian stage - only at final approval
            // Notifications will be consolidated and sent when supply office approves

            $label = $statusValue === 'approved' ? 'approved' : 'rejected';
            return redirect()->route('custodian.index')
                             ->with('success', ucfirst($custodianType) . " request {$label} successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Custodian update failed for request ' . ($validated['id'] ?? 'unknown'), ['exception' => $e]);
            return redirect()->back()->withErrors('Unable to process the request at this time.');
        }
        return redirect()->route('custodian.index')
                         ->with('success', ucfirst($custodianType) . " request {$label} successfully.");
    }

    private function getRequestsForCustodian(string $type, int $custodianId)
    {
        if ($type === 'venue') {
            $venues = Venue::where('custodian_id', $custodianId)->get(['id', 'name']);
            $venueIds = $venues->pluck('id');
            $venueNames = $venues->pluck('name');
            if ($venueNames->isEmpty()) {
                return collect([]);
            }

            return FacilityRequest::with(['requester', 'requestVenues.venue', 'requestEquipment.requestVenue.venue', 'requestEquipment.equipment', 'reservationSchedule'])
                ->upcomingReservation()
                ->visibleToCustodians() // B: outsider inquiries reach custodians only after IGP forwards them
                // DEC15-002: keep a request after the venue custodian confirms it (still pending
                // while the Supply Office verifies availability, equipment is reviewed and final
                // approval is given) and while it is being rescheduled. The Pending / For
                // Rescheduling / For Revision / Confirmed lists (ReservationQueues) decide where
                // it shows; this used to keep only untouched pending requests, so confirmed
                // ones vanished from Confirmed Requests until the final approval.
                ->whereIn('status', ['pending', 'needs_reschedule', 'approved'])
                ->where(function ($query) use ($venueIds, $venueNames) {
                $query->whereHas('requestVenues', function ($venueQuery) use ($venueIds) {
                    $venueQuery->whereIn('venue_id', $venueIds);
                });

                foreach ($venueNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesVenue($name));
                }
            })
            ->orderByDesc('created_at')
            ->get();
        }

        if ($type === 'equipment') {
            $equipmentNames = Equipment::where(function ($query) use ($custodianId) {
                $query->where('custodian_id', $custodianId)
                    ->orWhereJsonContains('authorized_custodian_ids', (string) $custodianId)
                    ->orWhereJsonContains('authorized_custodian_ids', (int) $custodianId);
            })->pluck('name');

            if ($equipmentNames->isEmpty()) {
                return collect([]);
            }

            $today = now()->toDateString();

            return FacilityRequest::with(['requester', 'requestVenues.venue', 'requestEquipment.requestVenue.venue', 'requestEquipment.equipment', 'reservationSchedule'])
                ->where(function ($stageQuery): void {
                    $stageQuery->where('status', 'approved')
                        ->orWhere(function ($pendingQuery): void {
                            $pendingQuery->where('status', 'pending')
                                ->where('supply_office_review_status', 'confirmed');
                        });
                })
                ->where(function ($dateQuery) use ($today): void {
                    $dateQuery->upcomingReservation()
                        ->orWhere(function ($pastDateQuery) use ($today): void {
                            $pastDateQuery->whereDate('end_date', '<', $today)
                                ->orWhere(function ($legacyDateQuery) use ($today): void {
                                    $legacyDateQuery->whereNull('end_date')
                                        ->whereDate('start_date', '<', $today);
                                })
                                ->orWhereHas('requestVenues', fn ($venueQuery) => $venueQuery->whereDate('end_date', '<=', $today));
                        });
                })
                ->where(function ($query) use ($equipmentNames) {
                foreach ($equipmentNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($name));
                }
            })
            ->orderByDesc('created_at')
            ->get()
            ->filter(function (FacilityRequest $facilityRequest): bool {
                if (in_array($facilityRequest->status, ['approved', 'completed'], true)) {
                    return $facilityRequest->getReservationLifecycleState() !== 'completed';
                }

                return $facilityRequest->getReservationLifecycleEndDateTime()->gte(now());
            })
            ->values();
        }

        // Fallback for generic custodians: show requests for any of their assigned venues or equipment.
        $venueNames = Venue::where('custodian_id', $custodianId)->pluck('name');
        $equipmentNames = Equipment::where('custodian_id', $custodianId)->pluck('name');
        if ($venueNames->isEmpty() && $equipmentNames->isEmpty()) {
            return collect([]);
        }

        return FacilityRequest::with('requester')->upcomingReservation()->where(function ($query) use ($venueNames, $equipmentNames) {
                foreach ($venueNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesVenue($name));
                }
                foreach ($equipmentNames as $name) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($name));
                }
            })
            ->orderByDesc('created_at')
            ->get();
    }

    public function returnEquipment(Request $request, $id)
    {
        $facilityRequest = FacilityRequest::findOrFail($id);
        $user = auth()->user();
        $this->authorize('returnEquipment', $facilityRequest);
        abort_unless(
            $facilityRequest->status === 'approved' && $facilityRequest->equipment_status === 'approved',
            403,
            'Equipment can only be returned for approved requests.'
        );

        // Validate input
        $validated = $request->validate([
            'equipment' => 'required|array',
            'equipment.*' => 'nullable|integer|min:0',
            'damaged_quantity' => 'nullable|array',
            'damaged_quantity.*' => 'nullable|integer|min:0',
            'missing_quantity' => 'nullable|array',
            'missing_quantity.*' => 'nullable|integer|min:0',
            'damage_remarks' => 'nullable|array',
            'missing_remarks' => 'nullable|array',
            'notes' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();

        try {
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)
                ->lockForUpdate()
                ->firstOrFail();
            $facilityRequest->markEquipmentReturned(
                $user->id,
                $validated['equipment'],
                $validated['notes'] ?? null,
                $validated['damaged_quantity'] ?? [],
                $validated['missing_quantity'] ?? [],
                $validated['damage_remarks'] ?? [],
                $validated['missing_remarks'] ?? []
            );

            DB::commit();

            return back()->with('success', 'Equipment returned successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Equipment return failed for request ' . $facilityRequest->id . ': ' . $e->getMessage(), ['exception' => $e]);
            return back()->withErrors(['return' => $e->getMessage()]);
        }
    }

    /**
     * Display venue management page for Venue Custodians.
     * 
     * Shows only venues assigned to this custodian.
     * Allows add, edit, enable/disable operations on own venues only.
     */
    public function venueManagement()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        // Load only venues assigned to this custodian
        $venues = \App\Models\Venue::where('custodian_id', $user->id)
            ->orderBy('name')
            ->get();

        return view('custodian.venue', [
            'user' => $user,
            'venues' => $venues,
        ]);
    }

    /**
     * Display equipment management page for Equipment Custodians.
     * 
     * Shows only equipment assigned to this custodian.
     * Allows add, edit, enable/disable operations on own equipment only.
     */
    public function equipmentManagement()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        // Load only equipment assigned to this custodian
        $equipment = \App\Models\Equipment::where('custodian_id', $user->id)
            ->orderBy('name')
            ->get();

        return view('custodian.equipment', [
            'user' => $user,
            'equipment' => $equipment,
            'outstandingReturns' => $this->outstandingReturnsByEquipment($user, $equipment),
        ]);
    }

    /**
     * FIX-003-DEC11: for each equipment item, the ended, approved reservations on which units issued
     * to this custodian are still outstanding (issued - returned - missing). Returns are always
     * recorded against a reservation; general inventory availability is never used as the limit.
     *
     * @return array<int, list<array{request: FacilityRequest, item: array<string, mixed>}>>
     */
    private function outstandingReturnsByEquipment(User $user, $equipment): array
    {
        if ($equipment->isEmpty()) {
            return [];
        }

        $requests = FacilityRequest::query()
            ->where('status', 'approved')
            ->where('equipment_status', 'approved')
            ->where(fn ($query) => $query->whereNull('equipment_returned_status')
                ->orWhereNotIn('equipment_returned_status', ['returned', 'fulfilled']))
            ->where(function ($query) use ($equipment) {
                foreach ($equipment as $item) {
                    $query->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($item->name));
                }
            })
            ->orderBy('end_date')
            ->get();

        $result = [];
        foreach ($requests as $facilityRequest) {
            try {
                if (now()->lt($facilityRequest->getReservationLifecycleEndDateTime())) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            foreach ($facilityRequest->getReturnableEquipmentForCustodian((int) $user->id) as $equipmentId => $item) {
                if ($item['outstanding'] > 0) {
                    $result[$equipmentId][] = ['request' => $facilityRequest, 'item' => $item];
                }
            }
        }

        return $result;
    }

    public function assignments()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        $custodianType = $user->custodianType();

        $venues = [];
        $equipment = [];

        if ($custodianType === 'venue' || $custodianType === null) {
            $venues = \App\Models\Venue::where('custodian_id', $user->id)->get();
        }

        if ($custodianType === 'equipment' || $custodianType === null) {
            $equipment = \App\Models\Equipment::where('custodian_id', $user->id)->get();
        }

        return view('custodian.assignments', [
            'user' => $user,
            'custodianType' => $custodianType,
            'venues' => $venues,
            'equipment' => $equipment,
        ]);
    }

    public function storeVenue(Request $request)
    {
        $user = Auth::user();
        // Custodians cannot create venues (spec section 6)
        abort(403, 'Custodians cannot create facilities. Facilities are created and assigned by administrators.');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        Venue::create($validated + ['custodian_id' => $user->id, 'is_active' => true]);

        return redirect()->route('custodian.venue')->with('success', 'Facility added successfully.');
    }

    public function updateVenue(Request $request, Venue $venue)
    {
        $user = Auth::user();
        abort_unless($user->isCustodianVenue() && $venue->custodian_id === $user->id, 403);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        if ($renameError = \App\Support\ResourceRename::venueError($validated['name'], $venue)) {
            return back()->withErrors(['name' => $renameError])->withInput();
        }
        $venue->update($validated);

        return redirect()->route('custodian.venue')->with('success', 'Facility updated successfully.');
    }

    /**
     * QA-2: only the Supply Office enables or disables venues (Venue Management). A
     * custodian sees the status but cannot change it, here or by sending the request.
     */
    public function toggleVenue(Venue $venue)
    {
        abort(403, 'Only the Supply Office can enable or disable facilities.');
    }

    public function storeEquipment(Request $request)
    {
        $user = Auth::user();
        // Custodians cannot create equipment (spec section 12)
        abort(403, 'Custodians cannot create equipment. Equipment is created and assigned by administrators.');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'quantity_available' => ['nullable', 'integer', 'min:0'],
        ]);
        $validated['quantity_available'] = min($validated['quantity'], $validated['quantity_available'] ?? $validated['quantity']);
        Equipment::create($validated + ['custodian_id' => $user->id, 'is_active' => true]);

        return redirect()->route('custodian.equipment')->with('success', 'Equipment added successfully.');
    }

    public function updateEquipment(Request $request, Equipment $equipment)
    {
        $user = Auth::user();
        abort_unless($user->isCustodianEquipment() && $equipment->custodian_id === $user->id, 403);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'quantity_available' => ['required', 'integer', 'min:0'],
        ]);
        $validated['quantity_available'] = min($validated['quantity'], $validated['quantity_available']);
        if ($renameError = \App\Support\ResourceRename::equipmentError($validated['name'], $equipment)) {
            return back()->withErrors(['name' => $renameError])->withInput();
        }
        $equipment->update($validated);

        return redirect()->route('custodian.equipment')->with('success', 'Equipment updated successfully.');
    }

    public function toggleEquipment(Equipment $equipment)
    {
        $user = Auth::user();
        abort_unless($user->isCustodianEquipment() && $equipment->custodian_id === $user->id, 403);
        
        $equipment->update(['is_active' => ! $equipment->is_active]);

        // Notify affected users (requestors with pending/approved requests using this equipment)
        try {
            $affectedRequestors = \App\Models\FacilityRequest::where(function ($query) use ($equipment) {
                $query->orWhere(fn ($subQuery) => $subQuery->matchesEquipment($equipment->name));
            })
            ->whereIn('status', ['pending', 'approved'])
            ->distinct()
            ->pluck('requested_by_id')
            ->filter()
            ->unique();

            foreach ($affectedRequestors as $requestorId) {
                $requestor = \App\Models\User::find($requestorId);
                if ($requestor) {
                    $requestor->notify(new \App\Notifications\ResourceStatusChanged(
                        $equipment,
                        $equipment->is_active ? 'enabled' : 'disabled',
                        'equipment',
                        $user->name
                    ));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Failed to notify users of equipment status change: ' . $e->getMessage());
        }

        return redirect()->route('custodian.equipment')->with('success', 'Equipment availability updated.');
    }

    /**
     * Report an equipment issue (damage, loss, malfunction).
     * Equipment Custodian can report problems with assigned equipment.
     * Report is stored in audit logs for Admin review.
     */
    public function reportEquipmentIssue(Request $request, Equipment $equipment)
    {
        $user = Auth::user();
        
        // Authorization: verify equipment custodian role and ownership
        abort_unless(
            $user->isCustodianEquipment() && $equipment->custodian_id === $user->id,
            403
        );

        // Validate report submission
        $validated = $request->validate([
            'issue_type' => ['required', 'in:damaged,lost,non_functional,other'],
            'quantity_affected' => ['required', 'integer', 'min:1', 'max:' . $equipment->quantity],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        // Store the report in audit logs
        \App\Models\AuditLog::create([
            'actor_id' => $user->id,
            'action' => 'equipment_issue_reported',
            'details' => "Equipment '{$equipment->name}' issue reported by Custodian {$user->name}",
            'new_values' => [
                'equipment_id' => $equipment->id,
                'equipment_name' => $equipment->name,
                'issue_type' => $validated['issue_type'],
                'quantity_affected' => $validated['quantity_affected'],
                'description' => $validated['description'] ?? null,
                'custodian_id' => $user->id,
                'custodian_name' => $user->name,
            ],
        ]);

        // Send notification to admin/supply office (using existing notification system)
        try {
            $adminUsers = \App\Models\User::whereIn('role', ['admin', 'supply-office'])
                ->where('is_active', true)
                ->get();
            
            foreach ($adminUsers as $admin) {
                $admin->notify(new \App\Notifications\EquipmentIssueReported(
                    $equipment,
                    $validated['issue_type'],
                    $validated['quantity_affected'],
                    $validated['description'] ?? '',
                    $user->name
                ));
            }
        } catch (\Throwable $e) {
            \Log::warning('Failed to notify admin of equipment issue: ' . $e->getMessage());
            // Continue even if notification fails
        }

        return redirect()->route('custodian.equipment')
                       ->with('success', "Equipment issue reported successfully. Administrators have been notified.");
    }

    /**
     * Handle equipment return from custodian
     * Validates quantity returned, condition, and records in audit log
     * Sends notifications to admin users
     */
    public function submitEquipmentReturn(Request $request, Equipment $equipment)
    {
        /** @var User $user */
        $user = Auth::user();

        // Verify authorization: user must be equipment custodian AND equipment must be assigned to user
        abort_unless($user->isCustodianEquipment() && $equipment->custodian_id === $user->id, 403);

        // FIX-003-DEC11: a return is recorded against one reservation. The limit is that reservation's
        // outstanding issued quantity (issued - returned - missing), not "Total - Available" inventory.
        $errorBag = 'return_' . $equipment->id;
        $validated = $request->validateWithBag($errorBag, [
            'facility_request_id' => ['required', 'integer'],
            'quantity_returned' => ['required', 'integer', 'min:1'],
            'condition' => ['required', 'in:good,acceptable,poor'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ], [
            'facility_request_id.required' => 'Choose the reservation the equipment is being returned from.',
            'quantity_returned.min' => 'Enter a return quantity of at least 1.',
        ]);

        $facilityRequest = FacilityRequest::find($validated['facility_request_id']);
        if (! $facilityRequest) {
            return back()->withErrors(['quantity_returned' => 'That reservation could not be found.'], $errorBag)->withInput();
        }
        $this->authorize('returnEquipment', $facilityRequest);
        $quantity = (int) $validated['quantity_returned'];

        try {
            [$facilityRequest, $before, $after] = DB::transaction(function () use ($facilityRequest, $equipment, $user, $validated, $quantity) {
                $locked = FacilityRequest::whereKey($facilityRequest->id)->lockForUpdate()->firstOrFail();
                $item = $locked->getReturnableEquipmentForCustodian((int) $user->id)[(int) $equipment->id] ?? null;
                if (! $item) {
                    throw new \InvalidArgumentException("{$equipment->name} was not issued to you on reservation {$locked->control_number}.");
                }
                if ($item['outstanding'] <= 0) {
                    throw new \InvalidArgumentException("Nothing remains to return: all {$item['issued']} {$equipment->name} issued on {$locked->control_number} are already returned or recorded as missing.");
                }
                if ($quantity > $item['outstanding']) {
                    throw new \InvalidArgumentException("Only {$item['outstanding']} {$equipment->name} can still be returned on {$locked->control_number} ({$item['issued']} issued).");
                }

                $before = (int) Equipment::whereKey($equipment->id)->value('quantity_available');
                $notes = trim('Condition: ' . ucfirst($validated['condition']) . '. ' . ($validated['remarks'] ?? ''));
                $locked->markEquipmentReturned((int) $user->id, [(int) $equipment->id => $item['returned'] + $quantity], $notes);
                $after = (int) Equipment::whereKey($equipment->id)->value('quantity_available');

                \App\Models\AuditLog::create([
                    'actor_id' => $user->id,
                    'action' => 'equipment_returned',
                    'details' => "Equipment '{$equipment->name}' returned by Custodian {$user->name} for {$locked->control_number}",
                    'new_values' => [
                        'equipment_id' => $equipment->id,
                        'equipment_name' => $equipment->name,
                        'facility_request_id' => $locked->id,
                        'control_number' => $locked->control_number,
                        'quantity_returned' => $quantity,
                        'condition' => $validated['condition'],
                        'remarks' => $validated['remarks'] ?? null,
                        'quantity_available_before' => $before,
                        'quantity_available_after' => $after,
                    ],
                ]);

                return [$locked, $before, $after];
            });
        } catch (\Exception $e) {
            return back()->withErrors(['quantity_returned' => $e->getMessage()], $errorBag)->withInput();
        }

        // Send notifications to admin/supply office users
        try {
            $adminUsers = User::whereIn('role', ['admin', 'supply-office'])->get();
            foreach ($adminUsers as $admin) {
                $admin->notify(new \App\Notifications\EquipmentReturned(
                    $equipment->fresh(),
                    $user,
                    $quantity,
                    $validated['condition'],
                    $validated['remarks'] ?? null
                ));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to notify admins of equipment return: ' . $e->getMessage());
        }

        return redirect()->route('custodian.equipment')
                       ->with('success', "{$quantity} {$equipment->name} returned for {$facilityRequest->control_number}. Available quantity: {$before} → {$after}.");
    }
}
