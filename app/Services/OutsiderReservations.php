<?php

namespace App\Services;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Notifications\RequestStatusChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * DEC15-001 §3 / §5: the outsider reservation order.
 *
 *   Supply Office availability verification
 *   → Final Approval by the PIT Supply Office Admin, subject to requirements (not yet Confirmed)
 *   → IGP Coordination: the Request Letter and other requirements, optional schedule hold
 *   → Confirmed, once IGP records the requirements as completed and verified.
 *
 * IGP never approves or rejects: it can only confirm a reservation the Admin already approved.
 */
class OutsiderReservations
{
    /**
     * Records the Admin's Final Approval subject to requirements. Call inside the caller's
     * transaction, after its approval checks. The status stays pending (not Confirmed).
     */
    public function grantFinalApproval(FacilityRequest $request, User $approver): void
    {
        $request->forceFill([
            'approved_by_id' => $approver->getKey(),
            'approved_by' => $approver->name,
            'approved_date' => now(),
            'outsider_stage' => 'approved',
        ])->save();
        $request->recordApprovalSignature('final', $approver);
        $request->addHistory(
            'final_approved',
            'Final approval granted by ' . $approver->name . ', subject to requirements. IGP coordinates the Request Letter and other requirements with the client; '
                . 'the reservation is confirmed only after they are completed and verified.',
            $approver->getKey()
        );
    }

    /** Tells the client and IGP after the Final Approval (call after commit). */
    public function notifyFinalApproval(FacilityRequest $request, User $approver): void
    {
        $actor = $approver->name . ' - PIT Supply Office Admin';
        try {
            $request->requester?->notify(new RequestStatusChanged($request, 'outsider_inquiry_approved', '', $actor));
            Notification::send(
                User::query()->withAnyRole(['igp'])->where('is_active', true)->get(),
                new RequestStatusChanged($request, 'outsider_inquiry_approved', '', $actor)
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * IGP records the requirements as completed and verified; the reservation the Admin
     * approved becomes Confirmed. The schedule is checked again first.
     */
    public function confirmAfterRequirements(FacilityRequest $request, User $igp, string $notes): FacilityRequest
    {
        $availability = app(AvailabilityService::class);

        $confirmed = DB::transaction(function () use ($request, $igp, $notes, $availability): FacilityRequest {
            $availability->lockResourcesForFacilityRequests($request);
            $locked = FacilityRequest::query()->lockForUpdate()->findOrFail($request->id);
            abort_unless(
                $locked->outsider_stage === 'igp_coordination' && $locked->status === 'pending' && $locked->outsiderFinalApprovalGranted(),
                409,
                'This reservation is not waiting for its requirements to be confirmed.'
            );
            if ($conflict = $availability->checkFacilityRequest($locked, $locked->id)) {
                throw ValidationException::withMessages([
                    'notes' => 'The reservation cannot be confirmed: ' . $conflict . ' Ask the Supply Office to coordinate another schedule.',
                ]);
            }

            $locked->forceFill([
                'igp_requirements_reported_at' => now(),
                'status' => 'approved',
                'venue_status' => 'approved',
                'equipment_status' => 'approved',
                'outsider_hold_until' => null,
            ])->save();
            $locked->addHistory(
                'outsider_reservation_confirmed',
                'IGP (' . $igp->name . ') verified that the client completed the requirements: ' . $notes
                    . ' The reservation is confirmed (final approval by ' . ($locked->approved_by ?: 'the PIT Supply Office Admin') . ').',
                $igp->getKey()
            );

            return $locked;
        });

        try {
            $actor = $igp->name . ' - IGP';
            $confirmed->requester?->notify(new RequestStatusChanged($confirmed, 'outsider_reservation_confirmed', $notes, $actor));
            Notification::send(
                User::query()->withAnyRole(['admin', 'supply_office'])->where('is_active', true)->get(),
                new RequestStatusChanged($confirmed, 'outsider_reservation_confirmed', $notes, $actor)
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $confirmed;
    }
}
