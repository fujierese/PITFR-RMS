<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\RequestChangeRequest;
use App\Models\User;
use App\Models\Venue;
use App\Events\RequestCancelled;
use App\Notifications\RequestStatusChanged;
use App\Services\AvailabilityService;
use App\Support\EquipmentCustodianDecision;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Carbon\Carbon;

class RequestActionController extends Controller
{
    public function __construct(private readonly AvailabilityService $availabilityService)
    {
    }

    public function cancel($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);
        $user = Auth::user();
        abort_unless($user && (int) $user->id === (int) $facilityRequest->requested_by_id, 403);
        abort_unless(in_array($facilityRequest->status, ['pending', 'approved'], true), 403);

        $reservationDate = Carbon::parse($facilityRequest->start_date)->startOfDay();
        if ($reservationDate->lessThanOrEqualTo(now()->startOfDay())) {
            return back()->withErrors(['cancellation' => 'Cancellation must be requested no later than the calendar day before the reservation.']);
        }

        if ($facilityRequest->status === 'approved') {
            if ($facilityRequest->cancellation_status === 'pending') {
                return back()->withErrors(['cancellation' => 'A cancellation request is already awaiting Supply Office confirmation.']);
            }
            $facilityRequest->update([
                'cancellation_status' => 'pending',
                'cancellation_requested_by_id' => $user->id,
                'cancellation_requested_at' => now(),
                'cancellation_notes' => trim((string) $request->input('reason', '')),
            ]);
            $reason = 'Cancellation requested by ' . $user->name . '. Supply Office confirmation is required.';
            $facilityRequest->addHistory('cancellation_requested', $reason, $user->id);
            $this->notifyCancellationParties($facilityRequest, 'cancellation_requested', $reason, true);

            return back()->with('success', 'Cancellation requested. The approved reservation remains active until the Supply Office confirms it.');
        }

        DB::transaction(function () use ($facilityRequest, $user): void {
            $lockedRequest = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            if ($lockedRequest->status !== 'pending') {
                abort(409, 'This request can no longer be cancelled directly.');
            }
            $lockedRequest->update([
                'status' => 'cancelled',
                'venue_status' => 'cancelled',
                'equipment_status' => 'cancelled',
                'cancellation_status' => 'confirmed',
                'cancellation_requested_by_id' => $user->id,
                'cancellation_requested_at' => now(),
                'cancellation_reviewed_by_id' => $user->id,
                'cancellation_reviewed_at' => now(),
            ]);
            $lockedRequest->addHistory('cancelled', 'Pending request cancelled by ' . $user->name, $user->id);
        });
        $this->notifyCancellationParties($facilityRequest->fresh(), 'request_cancelled', 'Pending request cancelled by ' . $user->name . '.', false);
        app(\App\Services\EquipmentCustodianRouting::class)->notify($facilityRequest, 'cancelled');

        return redirect()->route('requestor.index')->with('success', 'Request cancelled successfully.');
    }

    private function notifyCancellationParties(FacilityRequest $facilityRequest, string $status, string $reason, bool $includeSupplyOffice): void
    {
        $recipientIds = Venue::query()->whereIn('name', $facilityRequest->getVenueNames())->pluck('custodian_id')
            ->merge($facilityRequest->getAssignedEquipmentCustodianIds())
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique();
        $recipients = User::query()->whereIn('id', $recipientIds)->get();
        if ($facilityRequest->requester) {
            $recipients->push($facilityRequest->requester);
        }
        if ($includeSupplyOffice) {
            $recipients = $recipients->merge(User::query()->withAnyRole(['admin', 'supply_office'])->get());
        }
        if ($facilityRequest->isOutsiderInquiry()) {
            // B.8: IGP follows every outsider inquiry through to its end.
            $recipients = $recipients->merge(User::query()->withAnyRole(['igp'])->get());
        }
        $recipients = $recipients->unique('id')->values();
        if ($status === 'request_cancelled') {
            event(new RequestCancelled(
                $facilityRequest->id,
                $facilityRequest->control_number,
                Auth::user()?->name ?? '',
                $facilityRequest->requested_by_id,
                $recipientIds->all()
            ));
        }

        Notification::send($recipients, new RequestStatusChanged(
            $facilityRequest,
            $status,
            $reason,
            Auth::user()?->name
        ));
    }

    public function submitChangeRequest($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);
        $user = Auth::user();

        abort_unless($user && $user->id === $facilityRequest->requested_by_id, 403);
        abort_unless($facilityRequest->status === 'pending'
            && ($facilityRequest->venue_status === 'approved' || $facilityRequest->equipment_status === 'approved'), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        if ($facilityRequest->requestChangeRequests()->where('status', 'pending')->exists()) {
            return redirect()->back()->withErrors(['reason' => 'A change request is already waiting for a decision.']);
        }

        $changeRequest = $facilityRequest->requestChangeRequests()->create([
            'requested_by_id' => $user->id,
            'reason' => trim($validated['reason']),
            'status' => 'pending',
        ]);
        $facilityRequest->addHistory('change_requested', 'Change requested by ' . $user->name . ': ' . $changeRequest->reason, $user->id);
        $this->notifyChangeRequestParties($facilityRequest, 'change_requested', $changeRequest->reason, $user);

        return redirect()->back()->with('success', 'Change request submitted for review.');
    }

    public function approveChangeRequest($facilityRequest, Request $request)
    {
        return $this->decideChangeRequest($facilityRequest, $request, 'approved');
    }

    public function rejectChangeRequest($facilityRequest, Request $request)
    {
        return $this->decideChangeRequest($facilityRequest, $request, 'rejected');
    }

    private function decideChangeRequest($facilityRequest, Request $request, string $decision)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);
        $user = Auth::user();
        $changeRequest = $facilityRequest->requestChangeRequests()->where('status', 'pending')->latest()->first();

        abort_unless($user && $changeRequest, 404);
        abort_unless($this->canDecideChangeRequest($facilityRequest, $user), 403);

        $notes = trim((string) $request->input('notes', ''));
        $changeRequest->update([
            'status' => $decision,
            'decided_by_id' => $user->id,
            'decided_at' => now(),
        ]);

        if ($decision === 'approved') {
            $facilityRequest->update([
                'status' => 'needs_reschedule',
                'venue_status' => 'needs_reschedule',
                'equipment_status' => 'needs_reschedule',
            ]);
            $detail = 'Change request approved by ' . $user->name . '. Requestor may edit and resubmit.';
        } else {
            $detail = 'Change request rejected by ' . $user->name . ($notes !== '' ? ': ' . $notes : '. Existing request approvals were preserved.');
        }

        $facilityRequest->addHistory('change_request_' . $decision, $detail, $user->id);
        $this->notifyRequestorForStatusChange($facilityRequest, $decision === 'approved' ? 'needs_revision' : 'change_request_rejected', $notes ?: $detail, null, [], $user->name);

        return redirect()->back()->with('success', $decision === 'approved'
            ? 'Change request approved. The requestor may now revise the request.'
            : 'Change request rejected. The existing request approvals were preserved.');
    }

    private function canDecideChangeRequest(FacilityRequest $facilityRequest, User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($facilityRequest->venue_status === 'approved' && $user->isCustodianVenue()) {
            return collect($facilityRequest->getVenueNames())->contains(fn (string $name) => $user->venues()->where('name', $name)->exists());
        }

        // Equipment custodians do not decide change requests: approving one reopens the
        // whole reservation (Additional Enhancements, part 1). The Supply Office does.
        return false;
    }

    private function notifyChangeRequestParties(FacilityRequest $facilityRequest, string $status, string $reason, User $requestor): void
    {
        $recipients = collect();
        if ($facilityRequest->venue_status === 'approved') {
            $recipients = $recipients->merge($facilityRequest->requestVenues()->with('venue.custodian')->get()->map(fn ($item) => $item->venue?->custodian));
        }
        if ($facilityRequest->equipment_status === 'approved') {
            $recipients = $recipients->merge(User::whereIn('id', Equipment::whereIn('name', $facilityRequest->getEquipmentItems())->pluck('custodian_id')->filter())->get());
        }
        $recipients = $recipients->merge(User::query()->whereIn('role', ['admin', 'supply_office'])->get())->filter()->unique('id');

        Notification::send($recipients, new RequestStatusChanged($facilityRequest, $status, $reason, $requestor->name));
    }

    public function custodianVerify($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isCustodian(), 403);
        $isVenueConfirmation = $user->isCustodianVenue()
            && $facilityRequest->supply_office_review_status === 'pending'
            && $facilityRequest->venue_status === 'pending';
        $isEquipmentApproval = ! $isVenueConfirmation
            && $user->isCustodianEquipment()
            && $facilityRequest->supply_office_review_status === 'confirmed'
            && $facilityRequest->getAssignedEquipmentForCustodian($user->id) !== [];
        if ($isVenueConfirmation) {
            $this->authorize('approveVenue', $facilityRequest);
            $authorizedAction = 'venue';
        } elseif ($isEquipmentApproval) {
            $this->authorize('approveEquipment', $facilityRequest);
            $authorizedAction = 'equipment';
        } else {
            $this->authorize('approve', $facilityRequest);
            $authorizedAction = null;
        }

        // Approval cutoff: approvals must happen before the reservation starts.
        if ($cutoff = \App\Support\ApprovalCutoff::reason($facilityRequest)) {
            return redirect()->back()->withErrors(['approval' => $cutoff]);
        }

        DB::beginTransaction();

        try {
            $this->availabilityService->lockResourcesForFacilityRequests($facilityRequest);
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
                DB::rollBack();
                return redirect()->back()->withErrors('A suggested schedule is awaiting responses. Custodian actions are paused until it is answered.');
            }

            $isVenueConfirmation = $user->isCustodianVenue()
                && $facilityRequest->supply_office_review_status === 'pending'
                && $facilityRequest->venue_status === 'pending';
            $assignedEquipment = $facilityRequest->getAssignedEquipmentForCustodian($user->id);
            $isEquipmentApproval = ! $isVenueConfirmation
                && $user->isCustodianEquipment()
                && $facilityRequest->supply_office_review_status === 'confirmed'
                && $assignedEquipment !== [];

            if (($isVenueConfirmation && $authorizedAction !== 'venue')
                || ($isEquipmentApproval && $authorizedAction !== 'equipment')) {
                DB::rollBack();
                return redirect()->back()->withErrors('The request workflow changed. Refresh the page and review the current action.');
            }

            if ($isVenueConfirmation) {
                $this->authorize('approveVenue', $facilityRequest);
            } elseif ($isEquipmentApproval) {
                $this->authorize('approveEquipment', $facilityRequest);
            } elseif ($user->isCustodianVenue()) {
                DB::rollBack();
                return redirect()->back()->withErrors('Facility availability can only be confirmed before the Supply Office review.');
            } elseif ($user->isCustodianEquipment()) {
                DB::rollBack();
                return redirect()->back()->withErrors('The facility custodian and Supply Office must confirm availability before equipment review can begin.');
            } else {
                DB::rollBack();
                abort(403);
            }

            // REQ-13: a deactivated venue or item blocks approval, even for an urgent request.
            $inactiveMessage = $this->availabilityService->inactiveResourceMessage($facilityRequest);
            if ($inactiveMessage !== null) {
                DB::rollBack();
                return redirect()->back()->withErrors($inactiveMessage);
            }

            // Follow-up fixes: the venue custodian confirms their own venue(s); approved
            // bookings and closures block, a request still waiting for review does not.
            // Re-checked here, under lock, so a conflict that appeared meanwhile is caught.
            $conflictMessage = null;
            if ($isVenueConfirmation) {
                foreach ($facilityRequest->getVenueNames() as $venueName) {
                    if (! $user->venues()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($venueName))])->exists()) {
                        continue;
                    }
                    $check = $this->availabilityService->checkVenueForCustodian($facilityRequest, $venueName);
                    if ($check['conflict'] !== null) {
                        $conflictMessage = 'A conflict appeared since you checked: ' . $check['conflict'] . ' Suggest a new schedule instead.';
                        break;
                    }
                }
            } else {
                $conflictMessage = $this->checkHybridResources($facilityRequest);
            }
            if ($conflictMessage) {
                if ($isVenueConfirmation && $facilityRequest->is_emergency) {
                    $approvedConflicts = $this->availabilityService->getApprovedVenueConflicts($facilityRequest);
                    $conflictIds = $approvedConflicts->pluck('control_number')->filter()->implode(', ');
                    $facilityRequest->addHistory(
                        'urgent_conflict_detected',
                        'Urgent priority conflict detected during Facility Custodian review.'
                            . ($conflictIds !== '' ? ' Affected approved reservation(s): ' . $conflictIds . '.' : '')
                            . ' Human decision required before Supply Office confirmation; no reservation was cancelled or moved.',
                        $user->id
                    );
                } else {
                    DB::rollBack();
                    return redirect()->back()->withErrors($conflictMessage);
                }
            }

            if ($isVenueConfirmation && $facilityRequest->venue_status === 'approved') {
                DB::rollBack();
                return redirect()->back()->with('info', 'Your endorsement has already been recorded.');
            }
            // Part 2: the custodian's own venues in this request.
            $ownVenues = $isVenueConfirmation
                ? array_values(array_filter($facilityRequest->getVenueNames(), fn ($name) => $user->venues()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])->exists()))
                : [];
            if ($isVenueConfirmation && \App\Models\FacilityRequest::venueVerificationEnabled()
                && $ownVenues !== [] && collect($ownVenues)->every(fn ($name) => $facilityRequest->venueConfirmation($name) !== null)) {
                DB::rollBack();
                return redirect()->back()->with('info', 'Your facility confirmation has already been recorded.');
            }
            // Part 2: a capacity exception is decided by the custodian before the venue is confirmed.
            if ($isVenueConfirmation && \App\Services\CapacityExceptions::enabled()) {
                $openCapacity = array_values(array_filter($ownVenues, function ($name) use ($facilityRequest) {
                    $exception = collect($facilityRequest->capacityExceptionVenues())->keys()->first(fn ($v) => mb_strtolower(trim((string) $v)) === mb_strtolower(trim($name)));
                    return $exception !== null && ($facilityRequest->capacityDecision((string) $exception)['decision'] ?? null) !== 'approved';
                }));
                if ($openCapacity !== []) {
                    DB::rollBack();
                    return redirect()->back()->withErrors(['capacity' => 'Decide the capacity exception for ' . implode(', ', $openCapacity) . ' first.']);
                }
            }
            if ($isEquipmentApproval && $facilityRequest->getCustodianEquipmentStatus((int) $user->id) === 'approved') {
                DB::rollBack();
                return redirect()->back()->with('info', 'Your endorsement has already been recorded.');
            }

            if ($facilityRequest->status === 'approved' || $facilityRequest->status === 'rejected') {
                DB::rollBack();
                return redirect()->back()->with('info', 'This request is no longer awaiting custodial verification.');
            }

            if ($isEquipmentApproval && $facilityRequest->equipment_status === 'approved') {
                DB::rollBack();
                return redirect()->back()->with('info', 'This equipment requirement is already satisfied by an authorized custodian.');
            }

            $waitingForOtherVenues = [];
            if ($isVenueConfirmation) {
                // Part 2: each venue is confirmed by its own custodian; the venue step is
                // complete once every venue with a custodian is confirmed.
                if (\App\Models\FacilityRequest::venueVerificationEnabled()) {
                    $facilityRequest->recordVenueConfirmation($ownVenues !== [] ? $ownVenues : $facilityRequest->getVenueNames(), $user);
                    $waitingForOtherVenues = $facilityRequest->venuesAwaitingConfirmation();
                }
                if ($waitingForOtherVenues === []) {
                    $facilityRequest->venue_status = 'approved';
                }
                $facilityRequest->recordApprovalSignature('venue', $user);
                $venueNames = $ownVenues !== [] ? $ownVenues : $facilityRequest->getVenueNames();
                $venueLabel = $venueNames !== [] ? implode(', ', $venueNames) : 'Facility';
                $startDate = $facilityRequest->start_date
                    ? \Carbon\Carbon::parse($facilityRequest->start_date)->format('M j, Y')
                    : 'N/A';
                $facilityRequest->addHistory(
                    'custodian_endorsed',
                    'Facility Availability confirmed by ' . $user->name . ', ' . $venueLabel . "\n"
                        . $startDate . "\n"
                        . 'Validation: No approved booking or active scheduling conflict found',
                    $user->id
                );
            } elseif ($isEquipmentApproval) {
                $statuses = $facilityRequest->equipment_custodian_statuses ?? [];
                $statuses[$user->id] = 'approved';
                $facilityRequest->equipment_custodian_statuses = $statuses;
                $facilityRequest->save();
                $facilityRequest->recomputeEquipmentStatus();
                $facilityRequest->recordApprovalSignature('equipment', $user);
                $facilityRequest->save();
                $facilityRequest->addHistory('custodian_endorsed', 'Equipment request verified and endorsed by ' . $user->name, $user->id);
            }

            $facilityRequest->save();
            $this->notifyRequestorForStatusChange(
                $facilityRequest,
                $isVenueConfirmation ? 'venue_approved' : 'equipment_approved',
                $request->input('notes', ''),
                $isVenueConfirmation ? $this->venueActorLabel($facilityRequest, $user) : null,
                $isVenueConfirmation ? [] : [$this->equipmentActorLabel($facilityRequest, $user)],
            );
            DB::commit();

            return redirect()->back()->with(
                'success',
                $isVenueConfirmation
                    ? ($waitingForOtherVenues !== []
                        ? 'Your facility is confirmed. Waiting for the custodian of: ' . implode(', ', $waitingForOtherVenues) . '.'
                        : 'Facility availability confirmed. The request is now waiting for Supply Office confirmation.')
                    : 'Assigned equipment approval recorded.'
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Custodian verification failed for request ' . $facilityRequest->id, ['exception' => $e]);
            return redirect()->back()->withErrors('Unable to verify request at this time.');
        }
    }

    public function custodianRequestRevision($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isCustodian(), 403);
        // Equipment custodians decide only about their equipment; asking for a revision
        // reopens the whole reservation, so it is not theirs to do.
        abort_if($user->isCustodianEquipment(), 403);
        $this->authorize('reject', $facilityRequest);

        $notes = $request->input('notes', 'Revision requested by custodian.');

        DB::beginTransaction();

        try {
            if ($facilityRequest->histories()->where('action', 'revision_requested')->exists()) {
                DB::rollBack();
                return redirect()->back()->with('info', 'A revision request has already been recorded for this request.');
            }

            if ($user->isCustodianVenue()) {
                $facilityRequest->venue_status = 'pending';
                $facilityRequest->venue_notes = $notes;
            } elseif ($user->isCustodianEquipment()) {
                $statuses = $facilityRequest->equipment_custodian_statuses ?? [];
                $statuses[$user->id] = 'revision_requested';
                $facilityRequest->equipment_custodian_statuses = $statuses;
                $facilityRequest->recomputeEquipmentStatus();
            }

            $facilityRequest->status = 'pending';
            $facilityRequest->addHistory('revision_requested', 'Revision requested by ' . $user->name . ': ' . $notes, $user->id);
            $facilityRequest->save();
            $this->notifyRequestorForStatusChange(
                $facilityRequest,
                'revision_requested',
                $notes,
                $user->isCustodianVenue() ? $this->venueActorLabel($facilityRequest, $user) : null,
                $user->isCustodianVenue() ? [] : [$this->equipmentActorLabel($facilityRequest, $user)],
            );

            DB::commit();
            return redirect()->back()->with('success', 'Revision requested; requester has been notified.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors('Unable to request revision at this time.');
        }
    }

    public function custodianReject($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isCustodian(), 403);
        $isVenueAction = $user->isCustodianVenue()
            && $facilityRequest->supply_office_review_status === 'pending'
            && $facilityRequest->venue_status === 'pending';
        $isEquipmentAction = ! $isVenueAction
            && $user->isCustodianEquipment()
            && $facilityRequest->supply_office_review_status === 'confirmed'
            && $facilityRequest->getAssignedEquipmentForCustodian($user->id) !== [];
        if (! $isVenueAction && $user->isCustodianEquipment()) {
            return $this->declineAssignedEquipment($facilityRequest, $request, $user, $isEquipmentAction);
        }
        if ($isVenueAction) {
            $this->authorize('rejectVenue', $facilityRequest);
        } elseif ($isEquipmentAction) {
            $this->authorize('rejectEquipment', $facilityRequest);
        } else {
            $this->authorize('reject', $facilityRequest);
        }

        $notes = trim((string) $request->input('notes', ''));
        if ($isVenueAction) {
            $request->validate(['notes' => ['required', 'string', 'max:1000']]);
        } elseif (! $isEquipmentAction) {
            abort(409, 'The facility custodian and Supply Office must confirm availability before equipment review begins.');
        }

        DB::beginTransaction();

        try {
            if ($facilityRequest->status === 'approved' || $facilityRequest->status === 'rejected') {
                DB::rollBack();
                return redirect()->back()->with('info', 'This request is verified and endorsed to Supply Office for Approval.');
            }
            if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
                DB::rollBack();
                return redirect()->back()->withErrors('A suggested schedule is awaiting responses. Custodian actions are paused until it is answered.');
            }

            $statusField = $isVenueAction ? 'venue_status' : 'equipment_status';
            $notesField = $isVenueAction ? 'venue_notes' : 'equipment_notes';
            $statusUpdates = $isVenueAction
                ? [
                    $statusField => 'needs_reschedule',
                    $notesField => $notes,
                    'status' => 'pending',
                    'supply_office_review_status' => 'pending',
                ]
                : [
                    $statusField => 'rejected',
                    $notesField => $notes,
                    'status' => 'rejected',
                ];

            if ($statusField === 'equipment_status') {
                $equipmentCustodianStatuses = $facilityRequest->equipment_custodian_statuses ?? [];
                $equipmentCustodianStatuses[$user->id] = 'rejected';
                $statusUpdates['equipment_custodian_statuses'] = $equipmentCustodianStatuses;
            }

            $facilityRequest->update($statusUpdates);
            $facilityRequest->addHistory(
                $isVenueAction ? 'venue_availability_unavailable' : $statusField . '_rejected',
                $isVenueAction
                    ? 'Facility availability marked unavailable by ' . $user->name . ($notes !== '' ? ': ' . $notes : '') . ' Supply Office coordination is required.'
                    : 'Request rejected by ' . $user->name . ($notes !== '' ? ': ' . $notes : ''),
                $user->id
            );
            $this->notifyRequestorForStatusChange(
                $facilityRequest,
                $isVenueAction ? 'venue_availability_unavailable' : 'rejected',
                $notes,
                $isVenueAction ? $this->venueActorLabel($facilityRequest, $user) : null,
                $isVenueAction ? [] : [$this->equipmentActorLabel($facilityRequest, $user)],
            );

            DB::commit();
            if ($isVenueAction) {
                Notification::send(
                    User::query()->withAnyRole(['admin', 'supply_office'])->get(),
                    new RequestStatusChanged($facilityRequest, 'venue_availability_unavailable', $notes, $user->name)
                );
            }
            return redirect()->back()->with('success', 'Request rejected successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Custodian rejection failed for request ' . $facilityRequest->id, ['exception' => $e]);
            return redirect()->back()->withErrors('Unable to reject request at this time.');
        }
    }

    public function supplyFinalApproval($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isFinalApprover(), 403);
        // Approval cutoff: approvals must happen before the reservation starts.
        if ($cutoff = \App\Support\ApprovalCutoff::reason($facilityRequest)) {
            return redirect()->back()->withErrors(['approval' => $cutoff]);
        }

        DB::beginTransaction();

        try {
            $this->availabilityService->lockResourcesForFacilityRequests($facilityRequest);
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Additional Part 2: an urgent request whose overlap with approved reservations
            // was reviewed by the Supply Office may be approved. Urgency does not win by
            // itself: the overlap becomes a conflict the Supply Office resolves by hand.
            $urgentOverlapReviewed = $facilityRequest->is_emergency
                && $facilityRequest->histories()->where('action', 'urgent_conflict_acknowledged')->exists()
                && $this->availabilityService->getApprovedVenueConflicts($facilityRequest)->isNotEmpty();
            $conflictMessage = $urgentOverlapReviewed
                ? $this->availabilityService->checkFacilityRequest($facilityRequest, $facilityRequest->id, true)
                : $this->checkHybridResources($facilityRequest);
            if ($conflictMessage) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => $conflictMessage], 422);
                }

                return redirect()->back()->withErrors($conflictMessage);
            }

            if ($facilityRequest->status === 'approved' && ($facilityRequest->approved_by_id || $facilityRequest->approved_by)) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'This request is already approved.'], 409);
                }

                return redirect()->route('supply-office.index')->with('info', 'This request is already approved.');
            }

            if ($facilityRequest->status !== 'pending'
                || $facilityRequest->venue_status !== 'approved'
                || $facilityRequest->equipment_status !== 'approved') {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'Cannot finalize approval until both custodians have approved the request.',
                    ], 409);
                }

                return redirect()->back()->withErrors('Cannot finalize approval: required custodial endorsements are incomplete.');
            }

            // FIX-004-DEC11: re-validate Equipment Review from the endorsement records themselves, so a
            // stale or manually set equipment_status cannot satisfy it.
            $pendingEquipment = $facilityRequest->pendingEquipmentEndorsementItems();
            if ($pendingEquipment !== []) {
                DB::rollBack();
                $message = 'Cannot finalize approval: Equipment Review is incomplete. Still waiting for the Equipment Custodian endorsement of: ' . implode(', ', $pendingEquipment) . '.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 409);
                }

                return redirect()->back()->withErrors($message);
            }

            if (in_array($facilityRequest->supply_office_review_status, ['pending', 'unavailable'], true)) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Initial Supply Office availability review is incomplete.'], 409);
                }
                return redirect()->back()->withErrors('Initial Supply Office availability review must be confirmed before final approval.');
            }

            if (! $facilityRequest->capacityExceptionResolved()) {
                DB::rollBack();
                $message = 'The capacity exception has not been approved by the facility custodian.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 409);
                }
                return redirect()->back()->withErrors($message);
            }

            // DEC15-001 §5: an outsider inquiry gets Final Approval right after availability
            // verification (subject to requirements); IGP coordination follows it.
            if ($blocker = $facilityRequest->outsiderFinalApprovalBlocker()) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => $blocker], 409);
                }
                return redirect()->back()->withErrors($blocker);
            }

            if ($facilityRequest->requester && ! $facilityRequest->requester->isVerified()) {
                // D4: the requester's ID must be reviewed before final approval.
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => "The requester's ID has not been verified yet."], 409);
                }
                return redirect()->back()->withErrors("The requester's ID has not been verified yet. Review it under Account Verification before final approval.");
            }

            if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'A suggested schedule is awaiting responses.'], 409);
                }
                return redirect()->back()->withErrors('A suggested schedule is awaiting responses. Final approval is paused until it is answered.');
            }

            if ($facilityRequest->hasCustodianApprovalBy($user)) {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'A custodian cannot also provide final Supply Office approval for this request.'], 409);
                }
                return redirect()->back()->withErrors('A custodian cannot also provide final Supply Office approval for the same request.');
            }

            if ($facilityRequest->is_emergency && $facilityRequest->urgent_document_status !== 'validated') {
                DB::rollBack();
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'The urgent supporting document must be validated before approval.'], 409);
                }
                return redirect()->back()->withErrors('Validate the urgent supporting document before final approval.');
            }

            if ($facilityRequest->awaitingOutsiderFinalApproval()) {
                $outsiders = app(\App\Services\OutsiderReservations::class);
                $outsiders->grantFinalApproval($facilityRequest, $user);
                DB::commit();
                $outsiders->notifyFinalApproval($facilityRequest->fresh(), $user);
                $message = 'Final approval granted, subject to requirements. IGP now coordinates the Request Letter and other requirements with the client; the reservation is confirmed once they are completed.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message]);
                }

                return redirect()->route('supply-office.index')->with('success', $message);
            }

            $originalStatus = $facilityRequest->status;
            
            $facilityRequest->status = 'approved';
            $facilityRequest->approved_by_id = $user->getKey();
            $facilityRequest->approved_by = $user->name;
            $facilityRequest->approved_date = now();

            if ($facilityRequest->venue_status !== 'approved') {
                $facilityRequest->venue_status = 'approved';
            }
            if ($facilityRequest->equipment_status !== 'approved') {
                $facilityRequest->equipment_status = 'approved';
            }

            if (!$facilityRequest->save()) {
                throw new \Exception('Failed to save facility request changes.');
            }

            $facilityRequest->recordApprovalSignature('final', $user);
            $facilityRequest->addHistory('final_approved', 'Final approval granted by ' . $user->name, $user->getKey());
            if ($urgentOverlapReviewed) {
                app(\App\Services\SupplyOfficeDecisions::class)->recordUrgentConflicts($facilityRequest, $user);
            }

            // ✅ Only notify if status actually changed
            if ($originalStatus !== 'approved') {
                $approvalDetails = $facilityRequest->getConsolidatedApprovalDetails();
                $this->notifyRequestorForStatusChange(
                    $facilityRequest,
                    'approved',
                    $request->input('notes', ''),
                    $this->approvalActorLabel($facilityRequest, $approvalDetails['venue_custodian']),
                    $this->equipmentActorLabels($facilityRequest, $approvalDetails['equipment_custodians']),
                    'Supply Office',
                );
            }

            DB::commit();
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Request approved successfully']);
            }

            return redirect()->route('supply-office.index')->with('success', 'Final approval granted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Final approval failed for request ' . $facilityRequest->id, ['exception' => $e]);
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unable to finalize approval at this time.'], 500);
            }

            return redirect()->back()->withErrors('Unable to finalize approval at this time.');
        }
    }

    public function supplyDecline($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isFinalApprover(), 403);

        // Unified workflow: there is no Decline action on the normal path or in urgent
        // conflict resolution (enforced here, not only by hiding the button).
        return redirect()->route('request.show', $facilityRequest->id)
            ->withErrors(['decision' => 'Decline is not part of the reservation workflow. Use Request Revision or Suggest a New Schedule.']);

        // Additional Part 2: declining is a final administrative decision; it needs a
        // reason and a written explanation, shown in full on the request page.
        $validated = $request->validate([
            'decline_reason' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Services\SupplyOfficeDecisions::DECLINE_REASONS))],
            'notes' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'decline_reason.required' => 'Choose the reason for declining.',
            'notes.required' => 'Write an explanation for the requestor.',
            'notes.min' => 'Write a short explanation (at least 10 characters).',
        ]);
        $declineReason = \App\Services\SupplyOfficeDecisions::DECLINE_REASONS[$validated['decline_reason']];
        $decisions = app(\App\Services\SupplyOfficeDecisions::class);
        if ($decisions->openConflicts($facilityRequest)->isNotEmpty() && $facilityRequest->status !== 'rejected') {
            $decisions->resolve($facilityRequest, 'decline', ['reason' => $declineReason, 'explanation' => $validated['notes']], $user);

            return redirect()->route('request.show', $facilityRequest->id)->with('success', 'Reservation declined. The requestor and custodians were notified.');
        }

        DB::beginTransaction();

        try {
            if ($facilityRequest->status === 'rejected') {
                DB::rollBack();
                return redirect()->route('supply-office.index')->with('info', 'This request is already rejected.');
            }

            $originalStatus = $facilityRequest->status;
            
            $facilityRequest->status = 'rejected';
            $facilityRequest->approved_by_id = null;
            $facilityRequest->approved_by = null;
            $facilityRequest->approved_date = null;
            
            if (!$facilityRequest->save()) {
                throw new \Exception('Failed to save decline status.');
            }
            
            $facilityRequest->addHistory('final_rejected', 'Supply Office decision by ' . $user->name . ': Reservation declined. Reason: ' . $declineReason . '. ' . trim($validated['notes']), $user->getKey());
            \App\Models\AuditLog::create([
                'actor_id' => $user->id,
                'action' => 'supply_office_decline',
                'details' => "{$facilityRequest->control_number}: reservation declined",
                'old_values' => ['status' => $originalStatus],
                'new_values' => ['status' => 'rejected', 'reason' => $declineReason, 'explanation' => trim($validated['notes'])],
            ]);

            // ✅ Only notify if status actually changed (short notice; the full reason is on the request page)
            if ($originalStatus !== 'rejected') {
                $this->notifyRequestorForStatusChange(
                    $facilityRequest,
                    'rejected',
                    '',
                    null,
                    [],
                    $user->name . ' - Supply Office',
                );
            }

            DB::commit();
            return redirect()->route('supply-office.index')->with('success', 'Request declined successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Decline request failed for request ' . $facilityRequest->id, ['exception' => $e]);
            return redirect()->back()->withErrors('Unable to decline the request at this time.');
        }
    }

    /**
     * Additional Enhancements, part 1: an equipment custodian declines only the equipment
     * assigned to them, with a reason. Their own review record becomes "declined"
     * (stored as 'rejected' so the existing equipment summary keeps working); the
     * reservation's status is never changed here. The Supply Office decides next.
     */
    private function declineAssignedEquipment(FacilityRequest $facilityRequest, Request $request, User $user, bool $reviewOpen)
    {
        abort_unless($facilityRequest->getAssignedEquipmentForCustodian($user->id) !== [], 403);
        if (! $reviewOpen) {
            return redirect()->back()->withErrors('Equipment review opens after the facility custodian and Supply Office confirm availability.');
        }
        $this->authorize('rejectEquipment', $facilityRequest);

        $validated = $request->validate([
            'decline_reason' => ['required', Rule::in(array_keys(EquipmentCustodianDecision::DECLINE_REASONS))],
            'notes' => ['nullable', 'required_if:decline_reason,other', 'string', 'max:1000'],
            'unavailable' => ['nullable', 'array'],
            'unavailable.*' => ['nullable', 'integer', 'min:0'],
        ], [
            'decline_reason.required' => 'Choose why the equipment cannot be provided.',
            'decline_reason.in' => 'Choose one of the listed reasons.',
            'notes.required_if' => 'Explain the reason in the remarks.',
        ]);
        // FIX-01: identify the unavailable equipment and quantity (own items only; at most
        // the requested quantity). Without a breakdown, all assigned items are unavailable.
        $assigned = $facilityRequest->getAssignedEquipmentForCustodian($user->id);
        $unavailable = [];
        foreach ((array) ($validated['unavailable'] ?? []) as $item => $quantity) {
            $match = collect(array_keys($assigned))->first(fn ($name) => mb_strtolower(trim($name)) === mb_strtolower(trim((string) $item)));
            if ($match === null) {
                return redirect()->back()->withErrors(['unavailable' => 'You can only decline equipment assigned to you.'])->withInput();
            }
            if ((int) $quantity > (int) $assigned[$match]) {
                return redirect()->back()->withErrors(['unavailable' => "{$match}: no more than the {$assigned[$match]} requested can be unavailable."])->withInput();
            }
            if ((int) $quantity > 0) {
                $unavailable[$match] = (int) $quantity;
            }
        }
        if ($request->has('unavailable') && $unavailable === []) {
            return redirect()->back()->withErrors(['unavailable' => 'Enter the quantity that cannot be provided for at least one item.'])->withInput();
        }
        if ($unavailable === []) {
            $unavailable = array_map('intval', $assigned);
        }
        if ($validated['decline_reason'] === 'quantity' && trim((string) ($validated['notes'] ?? '')) === ''
            && collect($unavailable)->contains(fn ($qty, $item) => $qty < (int) ($assigned[$item] ?? 0))) {
            return redirect()->back()->withErrors(['notes' => 'Explain how many can be provided instead.'])->withInput();
        }
        $reason = EquipmentCustodianDecision::declineReasonLabel($validated['decline_reason']);
        $remarks = trim((string) ($validated['notes'] ?? ''));
        $breakdown = collect($unavailable)->map(fn ($qty, $item) => "{$item}: {$qty} of " . ($assigned[$item] ?? $qty) . ' unavailable')->implode('; ');
        $summary = $reason . ($breakdown !== '' ? ' (' . $breakdown . ')' : '') . ($remarks !== '' ? '. Remarks: ' . $remarks : '');

        DB::beginTransaction();

        try {
            $facilityRequest = FacilityRequest::whereKey($facilityRequest->id)->lockForUpdate()->firstOrFail();

            if ($facilityRequest->status !== 'pending') {
                DB::rollBack();
                return redirect()->back()->with('info', 'This request is no longer waiting for equipment review.');
            }
            if ($facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
                DB::rollBack();
                return redirect()->back()->withErrors('A suggested schedule is awaiting responses. Custodian actions are paused until it is answered.');
            }
            if ($facilityRequest->getCustodianEquipmentStatus((int) $user->id) !== 'pending') {
                DB::rollBack();
                return redirect()->back()->with('info', 'Your equipment decision has already been recorded.');
            }

            $items = implode(', ', array_keys($facilityRequest->getAssignedEquipmentForCustodian($user->id)));
            $statuses = $facilityRequest->equipment_custodian_statuses ?? [];
            $statuses[$user->id] = 'rejected';
            $facilityRequest->equipment_custodian_statuses = $statuses;
            $facilityRequest->equipment_notes = $summary;
            $facilityRequest->save();
            $facilityRequest->recomputeEquipmentStatus();
            $facilityRequest->addHistory(
                'equipment_declined',
                'Equipment declined by ' . $user->name . ($items !== '' ? ' (' . $items . ')' : '') . ': ' . $summary
                    . ' The reservation was not changed; the Supply Office will decide how to proceed.',
                $user->id
            );

            $this->notifyRequestorForStatusChange($facilityRequest, 'equipment_declined', $summary, null, [$this->equipmentActorLabel($facilityRequest, $user)]);
            $this->notifySupplyOffice($facilityRequest, 'equipment_declined', $summary, $user->name);

            DB::commit();

            return redirect()->back()->with('success', 'Equipment declined. The reservation itself was not changed; the Supply Office will review it.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Equipment decline failed for request ' . $facilityRequest->id, ['exception' => $e]);
            return redirect()->back()->withErrors('Unable to decline the equipment at this time.');
        }
    }

    /**
     * Additional Enhancements, part 1: report a problem with assigned equipment on a
     * request, before or after the reservation is confirmed. The report is recorded in
     * the request's history and sent to the Supply Office; nothing else changes.
     */
    public function custodianReportEquipmentIssue($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);

        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isCustodianEquipment(), 403);
        $assigned = $facilityRequest->getAssignedEquipmentForCustodian($user->id);
        abort_if($assigned === [], 403);

        $validated = $request->validate([
            'issue_item' => ['required', 'string', Rule::in(array_map('strval', array_keys($assigned)))],
            'issue_type' => ['required', Rule::in(array_keys(EquipmentCustodianDecision::ISSUE_TYPES))],
            'issue_remarks' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'issue_item.required' => 'Choose the equipment with the issue.',
            'issue_item.in' => 'Choose equipment assigned to you in this request.',
            'issue_type.required' => 'Choose the type of issue.',
            'issue_remarks.required' => 'Describe the issue.',
            'issue_remarks.min' => 'Describe the issue in a few words.',
        ]);

        if (! in_array($facilityRequest->status, ['pending', 'approved'], true)) {
            return redirect()->back()->withErrors('Issues can be reported only on pending or confirmed reservations.');
        }

        $summary = EquipmentCustodianDecision::issueTypeLabel($validated['issue_type']) . ' – ' . $validated['issue_item']
            . '. ' . trim($validated['issue_remarks']);

        DB::transaction(function () use ($facilityRequest, $user, $summary): void {
            $facilityRequest->addHistory(
                'equipment_issue_reported',
                'Equipment issue reported by ' . $user->name . ': ' . $summary
                    . ' The reservation was not changed; the Supply Office will review it.',
                $user->id
            );
            \App\Models\AuditLog::create([
                'actor_id' => $user->id,
                'action' => 'equipment_issue_reported',
                'details' => 'Equipment issue on request ' . $facilityRequest->control_number . ' reported by ' . $user->name,
                'new_values' => ['facility_request_id' => $facilityRequest->id, 'summary' => $summary],
            ]);
            $this->notifySupplyOffice($facilityRequest, 'equipment_issue_reported', $summary, $user->name);
        });

        return redirect()->back()->with('success', 'Equipment issue reported. The Supply Office has been notified; the reservation was not changed.');
    }

    private function notifySupplyOffice(FacilityRequest $facilityRequest, string $status, string $notes, string $actor): void
    {
        DB::afterCommit(function () use ($facilityRequest, $status, $notes, $actor): void {
            try {
                Notification::send(
                    User::query()->withAnyRole(['admin', 'supply_office'])->get(),
                    new RequestStatusChanged($facilityRequest, $status, $notes, $actor)
                );
            } catch (\Throwable $e) {
                Log::warning('Supply Office notification failed.', ['facility_request_id' => $facilityRequest->id, 'status' => $status, 'exception' => $e->getMessage()]);
            }
        });
    }

    /**
     * Additional Part 2: Request Revision, Assign Alternative Venue or Reschedule. Each
     * is accepted only when it applies to the request (see SupplyOfficeDecisions).
     */
    public function supplyDecision($facilityRequest, Request $request)
    {
        $facilityRequest = $this->resolveFacilityRequest($facilityRequest);
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && $user->isFinalApprover(), 403);

        $validated = $request->validate([
            'decision' => ['required', 'in:revision,alternative_venue,reschedule'],
            'venue' => ['required_if:decision,alternative_venue', 'nullable', 'string', 'max:255'],
            'start_date' => ['required_if:decision,reschedule', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'explanation' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'reason.required' => 'Give the reason for this decision.',
            'explanation.required' => 'Write an explanation for the requestor.',
            'explanation.min' => 'Write a short explanation (at least 10 characters).',
            'venue.required_if' => 'Choose the alternative facility.',
            'start_date.required_if' => 'Choose the new date.',
        ]);

        $decisions = app(\App\Services\SupplyOfficeDecisions::class);
        $options = $decisions->actionsFor($facilityRequest);
        $allowed = match ($validated['decision']) {
            'revision' => $options['revision'] !== [],
            'alternative_venue' => $options['alternative_venues'] !== [],
            'reschedule' => $options['schedules'] !== [],
        };
        if (! $allowed) {
            return back()->withErrors(['decision' => 'This action does not apply to the reservation right now.']);
        }
        if ($validated['decision'] !== 'revision' && $facilityRequest->revisionHistories()->where('status', 'pending')->exists()) {
            return back()->withErrors(['decision' => 'A suggested schedule is awaiting responses. Answer or withdraw it first.']);
        }

        $summary = $decisions->resolve($facilityRequest, $validated['decision'], $validated, $user);

        return redirect()->route('request.show', $facilityRequest->id)->with('success', $summary . ' The requestor and custodians were notified.');
    }

    private function resolveFacilityRequest($facilityRequest): FacilityRequest
    {
        if ($facilityRequest instanceof FacilityRequest) {
            if ($facilityRequest->exists) {
                return $facilityRequest;
            }

            if (!empty($facilityRequest->getKey())) {
                return FacilityRequest::findOrFail($facilityRequest->getKey());
            }
        }

        if (is_scalar($facilityRequest)) {
            return FacilityRequest::findOrFail((int) $facilityRequest);
        }

        throw new \InvalidArgumentException('Invalid facility request reference.');
    }

    private function notifyRequestorForStatusChange(
        FacilityRequest $facilityRequest,
        string $status,
        ?string $notes = null,
        ?string $venueCustodian = null,
        array $equipmentCustodians = [],
        ?string $supplyOffice = null
    ): void
    {
        $requester = $facilityRequest->requester()->first();
        if (! $requester) {
            return;
        }

        // Send only once the workflow change is committed: a rolled-back action
        // must not notify anyone, and a slow mail server must not hold row locks.
        DB::afterCommit(function () use ($requester, $facilityRequest, $status, $notes, $venueCustodian, $equipmentCustodians, $supplyOffice): void {
            try {
                $requester->notify(new RequestStatusChanged(
                    $facilityRequest,
                    $status,
                    $notes ?? '',
                    null,
                    $venueCustodian,
                    $equipmentCustodians,
                    $supplyOffice,
                ));
            } catch (\Throwable $e) {
                Log::warning('Request status notification failed after workflow update.', [
                    'facility_request_id' => $facilityRequest->id,
                    'status' => $status,
                    'exception' => $e->getMessage(),
                ]);
            }
        });
    }

    private function venueActorLabel(FacilityRequest $facilityRequest, User $user): string
    {
        $venues = $facilityRequest->getVenueNames();
        $venue = collect($venues)->first(fn (string $venueName) => $user->venues()->where('name', $venueName)->exists());

        return $user->name . ($venue ? " - {$venue} Facility Custodian" : ' - Facility Custodian');
    }

    private function equipmentActorLabel(FacilityRequest $facilityRequest, User $user): string
    {
        $equipment = array_keys($facilityRequest->getAssignedEquipmentForCustodian($user->id));
        $resource = $equipment !== [] ? implode(', ', $equipment) : 'Equipment';

        return "{$user->name} - {$resource} Equipment Custodian";
    }

    private function approvalActorLabel(FacilityRequest $facilityRequest, ?string $name): ?string
    {
        if (! $name) {
            return null;
        }

        $user = User::where('name', $name)->first();
        if (! $user) {
            return $name . ' - Facility Custodian';
        }

        return $this->venueActorLabel($facilityRequest, $user);
    }

    private function equipmentActorLabels(FacilityRequest $facilityRequest, array $names): array
    {
        return collect($names)->map(function (string $name) use ($facilityRequest): string {
            $user = User::where('name', $name)->first();
            return $user ? $this->equipmentActorLabel($facilityRequest, $user) : "{$name} - Equipment Custodian";
        })->values()->all();
    }

    private function checkHybridResources(FacilityRequest $facilityRequest): ?string
    {
        return $this->availabilityService->checkFacilityRequest($facilityRequest, $facilityRequest->id);
    }

    private function parseRequestDateTime($date, $time)
    {
        $dateString = $date instanceof \Carbon\Carbon ? $date->format('Y-m-d') : $date;
        $timeString = $time ?: '00:00';

        return \Carbon\Carbon::parse($dateString . ' ' . $timeString);
    }
}
