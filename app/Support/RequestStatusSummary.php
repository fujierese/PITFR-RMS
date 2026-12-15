<?php

namespace App\Support;

use App\Models\FacilityRequest;
use App\Services\ActivityProposals;
use Carbon\Carbon;

/**
 * FIX-01-DEC: the Request Details page shows four separate statuses instead of one
 * combined "overall status":
 *   approval   - Reservation Approval Status (Approved stays Approved after the event)
 *   event      - Event Status (Upcoming / Ongoing / Ended)
 *   equipment  - Equipment Return Status (Pending Return / Returned / Missing / Damaged)
 *   proposal   - Activity Proposal Submission Status (incl. Final Copy Overdue)
 * Every value is read from the stored records; nothing is inferred beyond them.
 */
class RequestStatusSummary
{
    /** @return array{label: string, tone: string, detail: ?string} */
    public static function approval(FacilityRequest $request): array
    {
        return match ($request->status) {
            'approved', 'completed' => [
                'label' => 'Approved',
                'tone' => 'emerald',
                'detail' => self::approvalSentence($request),
            ],
            'rejected' => ['label' => 'Rejected', 'tone' => 'rose', 'detail' => null],
            'cancelled' => ['label' => 'Cancelled', 'tone' => 'slate', 'detail' => null],
            'expired' => ['label' => 'Expired', 'tone' => 'slate', 'detail' => 'The start time passed before final approval.'],
            'needs_reschedule' => ['label' => 'Needs Reschedule', 'tone' => 'amber', 'detail' => 'A new date or time is needed before review continues.'],
            default => ['label' => 'Pending', 'tone' => 'amber', 'detail' => 'Current step: ' . self::approvalStage($request)],
        };
    }

    /** The approval-workflow step a pending request is at. */
    public static function approvalStage(FacilityRequest $request): string
    {
        if ($request->venue_status !== 'approved') {
            return 'Facility Verification';
        }
        if ($request->supply_office_review_status !== 'confirmed' && $request->supply_office_review_status !== null) {
            return 'Supply Office Availability Verification';
        }
        if ($request->getAdditionalEquipmentQuantities() !== [] && $request->equipment_status !== 'approved') {
            return 'Equipment Review';
        }

        return 'Final Approval';
    }

    /** "This reservation request was approved by the PIT Supply Office on [date] at [time]." */
    public static function approvalSentence(FacilityRequest $request): ?string
    {
        $approval = $request->histories()->whereIn('action', ['final_approved', 'approved'])->latest('occurred_at')->first();
        $at = $approval?->occurred_at ?? $request->approved_date;
        if (! $at) {
            return 'This reservation request was approved by the PIT Supply Office.';
        }
        $at = Carbon::parse($at)->timezone(config('app.timezone'));

        return 'This reservation request was approved by the PIT Supply Office on ' . $at->format('F j, Y') . ' at ' . $at->format('g:i A') . '.';
    }

    /** @return array{label: string, tone: string, detail: ?string} */
    public static function event(FacilityRequest $request, ?Carbon $now = null): array
    {
        if (in_array($request->status, ['rejected', 'cancelled', 'expired'], true)) {
            return ['label' => 'Not Held', 'tone' => 'slate', 'detail' => 'The reservation did not go ahead.'];
        }
        $now ??= now();
        $start = $request->getReservationLifecycleStartDateTime();
        $end = $request->getReservationLifecycleEndDateTime();

        return match (true) {
            $now->lt($start) => ['label' => 'Upcoming', 'tone' => 'sky', 'detail' => 'Starts ' . self::dateTime($start) . '.'],
            $now->lt($end) => ['label' => 'Ongoing', 'tone' => 'sky', 'detail' => 'Ends ' . self::dateTime($end) . '.'],
            default => ['label' => 'Ended', 'tone' => 'slate', 'detail' => 'Ended ' . self::dateTime($end) . '.'],
        };
    }

    /**
     * Equipment accountability from the custodians' return records. Unaccounted units stay
     * "Pending Return": they are Missing only when a custodian recorded them as missing.
     *
     * @return array{label: string, tone: string, detail: ?string, items: list<array{name: string, quantity: int, returned: int, damaged: int, missing: int, outstanding: int, status: string}>, applicable: bool}
     */
    public static function equipment(FacilityRequest $request, ?Carbon $now = null): array
    {
        $quantities = $request->getAdditionalEquipmentQuantities();
        if ($quantities === []) {
            return ['label' => 'No Equipment to Return', 'tone' => 'slate', 'detail' => null, 'items' => [], 'applicable' => false];
        }
        if (! in_array($request->status, ['approved', 'completed'], true)) {
            return ['label' => 'Not Applicable Yet', 'tone' => 'slate', 'detail' => 'Equipment is returned after an approved event ends.', 'items' => [], 'applicable' => false];
        }

        $returned = $damaged = $missing = [];
        foreach ((array) ($request->equipment_returned_items ?? []) as $record) {
            if (! is_array($record) || ! isset($record['equipment'])) {
                continue;
            }
            foreach ((array) $record['equipment'] as $item => $qty) {
                $returned[$item] = ($returned[$item] ?? 0) + max(0, (int) $qty);
            }
            foreach ((array) ($record['damaged'] ?? []) as $item => $qty) {
                $damaged[$item] = ($damaged[$item] ?? 0) + max(0, (int) $qty);
            }
            foreach ((array) ($record['missing'] ?? []) as $item => $qty) {
                $missing[$item] = ($missing[$item] ?? 0) + max(0, (int) $qty);
            }
        }
        $fulfilled = in_array($request->equipment_returned_status, ['returned', 'fulfilled'], true);
        $items = [];
        foreach ($quantities as $name => $quantity) {
            $quantity = (int) $quantity;
            $itemReturned = min($quantity, (int) ($returned[$name] ?? 0));
            $itemMissing = min($quantity - $itemReturned, (int) ($missing[$name] ?? 0));
            $itemDamaged = min($itemReturned, (int) ($damaged[$name] ?? 0));
            // Records from before per-item tracking: a fulfilled return counts as fully returned.
            if ($fulfilled && $itemReturned + $itemMissing === 0) {
                $itemReturned = $quantity;
            }
            $outstanding = max(0, $quantity - $itemReturned - $itemMissing);
            $items[] = [
                'name' => (string) $name,
                'quantity' => $quantity,
                'returned' => $itemReturned,
                'damaged' => $itemDamaged,
                'missing' => $itemMissing,
                'outstanding' => $outstanding,
                'status' => match (true) {
                    $outstanding > 0 => 'Pending Return',
                    $itemMissing > 0 => 'Missing',
                    $itemDamaged > 0 => 'Damaged',
                    default => 'Returned',
                },
            ];
        }

        $event = self::event($request, $now);
        $outstanding = array_sum(array_column($items, 'outstanding'));
        $anyMissing = array_sum(array_column($items, 'missing')) > 0;
        $anyDamaged = array_sum(array_column($items, 'damaged')) > 0;
        if ($event['label'] !== 'Ended' && $outstanding === array_sum(array_column($items, 'quantity'))) {
            return ['label' => 'Not Yet Due', 'tone' => 'slate', 'detail' => 'Equipment is returned after the event ends.', 'items' => $items, 'applicable' => true];
        }

        [$label, $tone, $detail] = match (true) {
            $outstanding > 0 => ['Pending Return', 'amber', $outstanding . ' ' . \Illuminate\Support\Str::plural('unit', $outstanding) . ' not yet accounted for.'],
            $anyMissing => ['Missing', 'rose', 'A custodian recorded missing equipment; it must still be accounted for.'],
            $anyDamaged => ['Damaged', 'rose', 'Returned, but damaged items cannot be lent out again.'],
            default => ['Returned', 'emerald', 'All equipment has been returned.'],
        };

        return ['label' => $label, 'tone' => $tone, 'detail' => $detail, 'items' => $items, 'applicable' => true];
    }

    /** @return array{label: string, tone: string, detail: ?string, applicable: bool} */
    public static function proposal(FacilityRequest $request): array
    {
        if (! ActivityProposals::enabled()) {
            return ['label' => 'Not Tracked', 'tone' => 'slate', 'detail' => null, 'applicable' => false];
        }
        // DEC15-001 §4: outsiders have no Draft/Final Copy classification or deadline.
        if ($request->isOutsiderInquiry() || ($request->requester?->isOutsider() ?? false)) {
            return $request->activity_proposal_file
                ? ['label' => 'Submitted', 'tone' => 'sky', 'detail' => 'Reviewed with the other requirements.', 'applicable' => false]
                : ['label' => 'Not Submitted', 'tone' => 'slate', 'detail' => 'Optional for outside requestors.', 'applicable' => false];
        }
        $summary = app(ActivityProposals::class)->summary($request);
        if ($summary['document'] === 'not_submitted' && ! $request->proposal_deadline) {
            return ['label' => 'Not Submitted', 'tone' => 'slate', 'detail' => 'No activity proposal has been uploaded.', 'applicable' => true];
        }
        $overdue = $summary['compliance'] === 'overdue';
        [$label, $tone] = match (true) {
            $summary['document'] === 'draft_submitted' && $overdue => ['Final Copy Overdue', 'rose'],
            $summary['document'] === 'not_submitted' && $overdue => ['Submission Overdue', 'rose'],
            $summary['document'] === 'verified' => ['Verified', 'emerald'],
            $summary['document'] === 'for_verification' => ['Final Copy Submitted', 'sky'],
            $summary['document'] === 'requires_correction' => ['Requires Correction', 'amber'],
            $summary['document'] === 'draft_submitted' => ['Draft Submitted', 'slate'],
            default => [$summary['document_label'], 'slate'],
        };

        return [
            'label' => $label,
            'tone' => $tone,
            'detail' => $overdue ? 'The reservation approval is not affected.' : $summary['compliance_label'],
            'applicable' => true,
        ];
    }

    public static function dateTime($value): string
    {
        return Carbon::parse($value)->timezone(config('app.timezone'))->format('M j, Y, g:i A');
    }
}
