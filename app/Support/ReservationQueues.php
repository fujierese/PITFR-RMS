<?php

namespace App\Support;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\RequestHistory;
use App\Models\ReservationConflict;
use App\Models\RevisionHistory;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-02: the Reservation Management lists, decided once for the signed-in user and
 * shared by the list pages and the sidebar counts.
 *
 *   pending        waiting for THIS user's action (their venue, their equipment, or the
 *                  Supply Office availability check)
 *   rescheduling   a new date/time is being worked out (suggested schedule awaiting answers,
 *                  urgent conflict, or the request marked for rescheduling)
 *   revision       returned to the requestor to correct or complete something
 *   confirmed      this user's own verification is done (custodian venue/equipment, or the
 *                  Supply Office availability confirmation) - not the reservation approval
 *   final_approval waiting for the PIT Supply Office Admin's decision (admin only)
 *   approved       final approval given (admin only)
 *   all            every request involving the custodian's venues or equipment
 *
 * Custodians only ever see requests that include one of their own resources.
 */
class ReservationQueues
{
    public const LABELS = [
        'all' => 'All Requests',
        'pending' => 'Pending Requests',
        'rescheduling' => 'For Rescheduling',
        'revision' => 'For Revision',
        'confirmed' => 'Confirmed Requests',
        'final_approval' => 'Final Approval',
        'approved' => 'Approved Requests',
    ];

    /** @return list<string> the lists this user has, in sidebar order */
    public static function listsFor(User $user): array
    {
        if ($user->isFinalApprover()) {
            return ['pending', 'rescheduling', 'revision', 'final_approval', 'approved'];
        }
        if ($user->isAdmin()) {
            return ['pending', 'rescheduling', 'revision', 'confirmed'];
        }
        if ($user->isCustodian()) {
            return ['all', 'pending', 'rescheduling', 'revision', 'confirmed'];
        }

        return [];
    }

    /** @return array<string, list<int>> list => request ids (cached for the current request) */
    public static function for(User $user): array
    {
        // Cached on the current HTTP request (sidebar + page share one computation).
        $key = 'pitfr.reservation_queues.' . $user->id;
        $cache = request()->attributes;
        if ($cache->has($key)) {
            return $cache->get($key);
        }

        $lists = array_fill_keys(array_keys(self::LABELS), []);
        $requests = FacilityRequest::query()
            ->whereIn('status', ['pending', 'needs_reschedule', 'approved'])
            ->with(['requestVenues', 'requestEquipment'])
            ->get();
        $revisionIds = self::revisionIds($requests);
        $reschedulingIds = self::reschedulingIds();

        $isCustodian = ! $user->isAdmin() && $user->isCustodian();
        $ownVenues = $isCustodian
            ? Venue::query()->where('custodian_id', $user->id)->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->all()
            : [];
        $hasEquipment = $isCustodian && Equipment::query()->where(fn ($q) => $q->where('custodian_id', $user->id)
            ->orWhereJsonContains('authorized_custodian_ids', (string) $user->id)
            ->orWhereJsonContains('authorized_custodian_ids', (int) $user->id))->exists();

        foreach ($requests as $request) {
            $list = null;
            if ($isCustodian) {
                if ($request->isAwaitingIgpReview()) {
                    continue; // DEC15-002: outsider inquiries reach custodians only after IGP forwards them
                }
                $venues = array_values(array_filter($request->getVenueNames(), fn ($n) => in_array(mb_strtolower(trim($n)), $ownVenues, true)));
                $equipment = $hasEquipment ? $request->getAssignedEquipmentForCustodian($user->id) : [];
                if ($venues === [] && $equipment === []) {
                    continue; // not one of this custodian's resources
                }
                $lists['all'][] = $request->id;
                $list = self::sharedList($request, $revisionIds, $reschedulingIds)
                    ?? self::custodianList($request, $user, $venues, $equipment);
            } elseif ($user->isAdmin()) {
                $list = self::sharedList($request, $revisionIds, $reschedulingIds)
                    ?? self::supplyList($request, $user->isFinalApprover());
            }
            if ($list !== null) {
                $lists[$list][] = $request->id;
            }
        }

        $cache->set($key, $lists);

        return $lists;
    }

    /** @return array<string, int> counts for the lists that need attention */
    public static function counts(User $user): array
    {
        $lists = self::for($user);

        return array_map('count', array_intersect_key($lists, array_flip(['pending', 'rescheduling', 'revision', 'final_approval'])));
    }

    public static function forget(User $user): void
    {
        request()->attributes->remove('pitfr.reservation_queues.' . $user->id);
    }

    private static function sharedList(FacilityRequest $request, array $revisionIds, array $reschedulingIds): ?string
    {
        if (in_array($request->status, ['pending', 'needs_reschedule'], true)
            && (($request->capacity_exception_status ?? null) === 'rejected' || in_array($request->id, $revisionIds, true))) {
            return 'revision';
        }
        if (in_array($request->id, $reschedulingIds, true)
            || $request->status === 'needs_reschedule'
            || ($request->status === 'pending' && ($request->venue_status === 'needs_reschedule' || $request->equipment_status === 'needs_reschedule'))) {
            return 'rescheduling';
        }

        return null;
    }

    private static function custodianList(FacilityRequest $request, User $user, array $venues, array $equipment): ?string
    {
        if ($request->status === 'pending') {
            // Their venue still needs their confirmation (or capacity decision).
            if ($venues !== [] && $request->supply_office_review_status === 'pending' && $request->venue_status === 'pending'
                && collect($venues)->contains(fn ($v) => $request->venueConfirmation($v) === null)) {
                return 'pending';
            }
            // Their equipment is open for review after both availability confirmations.
            if ($equipment !== [] && $request->supply_office_review_status === 'confirmed'
                && $request->effectiveCustodianEquipmentStatus((int) $user->id) === 'pending') {
                return 'pending';
            }
        }
        $venueDone = $venues !== [] && ($request->venue_status === 'approved'
            || collect($venues)->every(fn ($v) => $request->venueConfirmation($v) !== null));
        $equipmentDone = $equipment !== [] && $request->effectiveCustodianEquipmentStatus((int) $user->id) === 'approved';

        return ($venueDone || $equipmentDone) ? 'confirmed' : null;
    }

    private static function supplyList(FacilityRequest $request, bool $isFinalApprover): ?string
    {
        if ($request->status === 'approved') {
            return $isFinalApprover ? 'approved' : ($request->supply_office_review_status === 'confirmed' ? 'confirmed' : null);
        }
        if ($request->status !== 'pending') {
            return null;
        }
        if ($request->venue_status === 'approved' && $request->supply_office_review_status === 'pending' && $request->capacityExceptionResolved()) {
            return 'pending';
        }
        if (in_array($request->supply_office_review_status, [null, 'confirmed'], true) && $request->venue_status === 'approved') {
            if ($isFinalApprover) {
                // DEC15-001 §5: an outsider inquiry already given Final Approval (or not yet
                // verified) is with IGP / the client, not waiting for the Admin.
                if ($request->isOutsiderInquiry() && $request->outsiderFinalApprovalBlocker() !== null) {
                    return null;
                }

                return $request->equipment_status === 'approved' ? 'final_approval' : null;
            }

            return 'confirmed';
        }

        return null;
    }

    /** Requests whose latest revision-related event is a revision request (not yet resubmitted). */
    private static function revisionIds(Collection $requests): array
    {
        if ($requests->isEmpty()) {
            return [];
        }
        $latest = RequestHistory::query()
            ->whereIn('facility_request_id', $requests->pluck('id'))
            ->whereIn('action', ['revision_requested', 'requestor_edited', 'capacity_alternative_accepted'])
            ->orderBy('id')
            ->get(['facility_request_id', 'action'])
            ->groupBy('facility_request_id')
            ->map(fn ($rows) => $rows->last()->action);

        return $latest->filter(fn ($action) => $action === 'revision_requested')->keys()->map(fn ($id) => (int) $id)->all();
    }

    /** Requests with a suggested schedule awaiting answers or an open urgent conflict. */
    private static function reschedulingIds(): array
    {
        $ids = RevisionHistory::query()->where('status', 'pending')->pluck('facility_request_id')->all();
        if (Schema::hasTable('reservation_conflicts')) {
            $ids = array_merge($ids, ReservationConflict::query()->where('status', 'open')->pluck('affected_request_id')->all());
        }

        return array_map('intval', array_unique($ids));
    }
}
