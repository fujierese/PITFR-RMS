@extends('layouts.app')
@section('title', 'Request Details - ' . $request->control_number)

@php
    $currentUser = auth()->user();
    $dashboardRoute = route('requestor.index', ['tab' => 'requests']);
    if ($currentUser && $currentUser->isFacilityAdministrator()) {
        $dashboardRoute = route('supply-office.index');
    } elseif ($currentUser && $currentUser->isCustodian()) {
        $dashboardRoute = route('custodian.index');
    }

    $overallStatusTone = match($request->status) {
        'approved' => 'emerald',
        'rejected' => 'rose',
        'completed' => 'sky',
        'cancelled' => 'slate',
        'needs_reschedule' => 'amber',
        default => 'amber',
    };

    $requestStatusLabel = match($request->status) {
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'needs_reschedule' => 'Needs Reschedule',
        default => ucfirst(str_replace('_', ' ', (string) ($request->status ?? 'pending'))),
    };
    if ($request->status === 'pending' && $request->venue_status === 'approved' && $request->supply_office_review_status === 'confirmed') {
        $requestStatusLabel = match ($request->equipment_status) {
            'approved' => 'Awaiting Final Approval',
            'rejected' => 'Equipment Declined',
            default => 'Equipment Review',
        };
    }
    $reservationLifecycleState = $request->getReservationLifecycleState();
    // FIX-01-DEC: four separate statuses; the approval status is not replaced by event or
    // post-event state (an approved reservation stays Approved).
    $statusSummary = [
        'approval' => \App\Support\RequestStatusSummary::approval($request),
        'event' => \App\Support\RequestStatusSummary::event($request),
        'equipment' => \App\Support\RequestStatusSummary::equipment($request),
        'proposal' => \App\Support\RequestStatusSummary::proposal($request),
    ];
    if (in_array($request->status, ['approved', 'completed'], true)) {
        $requestStatusLabel = 'Approved';
        $overallStatusTone = 'emerald';
    }
    $reservationLifecycleStepLabel = in_array($request->status, ['approved', 'completed'], true)
        ? $request->getReservationLifecycleLabel()
        : 'Reservation';

    $venueNames = $request->getVenueNames();
    $equipmentItems = $request->getEquipmentItems();
    $venueIncludedEquipmentNames = [];
    foreach ($venueNames as $venueName) {
        $venueIncludedEquipmentNames = array_merge(
            $venueIncludedEquipmentNames,
            \App\Services\VenueEquipmentPolicy::getDefaultEquipment($venueName)
        );
    }
    $normalizedVenueIncludedEquipmentNames = array_map(
        static fn (string $name): string => mb_strtolower(trim($name)),
        array_unique($venueIncludedEquipmentNames)
    );
    $additionalEquipmentItems = array_values(array_filter(
        $equipmentItems,
        static fn (string $name): bool => !in_array(
            mb_strtolower(trim($name)),
            $normalizedVenueIncludedEquipmentNames,
            true
        )
    ));
    $additionalEquipmentQuantities = $request->getAdditionalEquipmentQuantities();
    $additionalEquipmentAllocations = $request->getAdditionalEquipmentAllocations();
    if ($additionalEquipmentAllocations !== []) {
        $additionalEquipmentItems = array_keys($additionalEquipmentQuantities);
    }
    $hasAdditionalEquipment = $additionalEquipmentItems !== [] || $request->providedEquipmentNeedsReview();
    $returnOutstandingQuantities = $request->getEquipmentReturnOutstandingQuantities();
    // FIX-003-DEC11: the form lists only equipment issued on this reservation that is assigned to this
    // custodian and still has units outstanding (issued - returned - missing), keyed by equipment ID.
    $returnFormItems = [];
    $returnableForCustodian = [];
    if ($currentUser && $currentUser->isCustodianEquipment()) {
        $returnableForCustodian = $request->getReturnableEquipmentForCustodian((int) $currentUser->id);
        $returnFormItems = array_filter($returnableForCustodian, fn (array $item): bool => $item['outstanding'] > 0);
    }
    $canRecordEquipmentReturn = $currentUser
        && $currentUser->isCustodianEquipment()
        && $request->status === 'approved'
        && $request->equipment_status === 'approved'
        && $reservationLifecycleState === 'equipment_return_pending';
    $canVenueCustodianReschedule = $currentUser
        && $currentUser->isCustodianVenue()
        && $request->status === 'pending'
        && in_array($request->venue_status, ['pending', 'needs_reschedule'], true)
        && in_array($request->supply_office_review_status, ['pending', 'unavailable'], true)
        && !$pendingRevision;
    $assignedVenueNames = $currentUser && $currentUser->isCustodianVenue()
        ? $currentUser->venues()->pluck('name')->map(fn ($name) => mb_strtolower(trim($name)))
        : collect();
    $canConfirmVenueAvailability = $currentUser
        && $currentUser->isCustodianVenue()
        && $request->status === 'pending'
        && $request->venue_status === 'pending'
        && $request->supply_office_review_status === 'pending'
        && collect($request->getVenueNames())
            ->map(fn ($name) => mb_strtolower(trim($name)))
            ->intersect($assignedVenueNames)
            ->isNotEmpty();
    // Additional Part 2: approvals close when the reservation starts or the request expired.
    $approvalCutoffReason = in_array($request->status, ['pending', 'needs_reschedule', 'expired'], true)
        ? \App\Support\ApprovalCutoff::reason($request)
        : null;
    if ($approvalCutoffReason) {
        $canConfirmVenueAvailability = false;
    }
    $canApproveAssignedEquipment = ! $approvalCutoffReason && $currentUser
        && $currentUser->isCustodianEquipment()
        && $request->status === 'pending'
        && $request->supply_office_review_status === 'confirmed'
        && $request->effectiveCustodianEquipmentStatus((int) $currentUser->id) === 'pending'
        && $request->getAssignedEquipmentForCustodian((int) $currentUser->id) !== [];
    $supplyOfficeReviewStatus = $request->supply_office_review_status;
    $supplyOfficeReviewComplete = $supplyOfficeReviewStatus === 'confirmed'
        || ($supplyOfficeReviewStatus === null
            && ($request->venue_status !== 'pending' || $request->equipment_status !== 'pending'));

    // FIX-004-DEC11: Equipment Review is derived from the required endorsement records of THIS
    // reservation (the same records the summary and Final Approval use), never from a stored flag alone.
    $equipmentReviewDerived = $request->derivedEquipmentReviewStatus();
    $hasEquipmentReview = $hasAdditionalEquipment || $equipmentReviewDerived !== 'not_required';
    $equipmentStageComplete = in_array($equipmentReviewDerived, ['approved', 'not_required'], true)
        && $request->equipment_status !== 'rejected';
    $isOutsiderWorkflow = $request->isOutsiderInquiry();

    // The displayed sequence follows the requestor classification.
    // DEC15-001 §5 (outsiders): Submitted (incl. IGP intake) → Facility Verification →
    // Supply Office Availability Verification → Final Approval → IGP Coordination → Confirmed.
    $workflowSteps = [['label' => 'Submitted', 'key' => 'submitted']];
    $workflowSteps[] = ['label' => 'Facility Verification', 'key' => 'venue'];
    $workflowSteps[] = ['label' => 'Supply Office Availability Verification', 'key' => 'supply_office'];
    if ($hasEquipmentReview) {
        $workflowSteps[] = ['label' => 'Equipment Review', 'key' => 'equipment'];
    }
    $workflowSteps[] = ['label' => 'Final Approval', 'key' => 'approval'];
    if ($isOutsiderWorkflow) {
        $workflowSteps[] = ['label' => 'IGP Coordination', 'key' => 'igp_coordination'];
        $workflowSteps[] = ['label' => 'Confirmed', 'key' => 'confirmed'];
    }
    $outsiderFinalGranted = $isOutsiderWorkflow && $request->outsiderFinalApprovalGranted();
    $outsiderConfirmed = $isOutsiderWorkflow && in_array($request->status, ['approved', 'completed'], true);

    // QA-4: the Venue Check stage shows what actually happened. A venue that needs another
    // schedule, or a suggested new schedule, is not a failed check; only a rejection is.
    $scheduleChanges = $request->revisionHistories()->with('revisedBy')->get();
    $latestScheduleChange = $scheduleChanges->first();
    $venueStage = match (true) {
        $request->venue_status === 'rejected' => ['state' => 'rejected', 'label' => 'Facility rejected'],
        $pendingRevision !== null => ['state' => 'rescheduled', 'label' => 'Suggested new schedule: waiting for response'],
        $request->venue_status === 'needs_reschedule' && $latestScheduleChange?->status === 'rejected' => ['state' => 'warning', 'label' => 'Rescheduling declined'],
        $request->venue_status === 'needs_reschedule' => ['state' => 'warning', 'label' => 'Awaiting Supply Office coordination'],
        $request->venue_status === 'approved' && $latestScheduleChange?->status === 'accepted' => ['state' => 'approved', 'label' => 'Schedule rescheduled and confirmed'],
        $request->venue_status === 'approved' => ['state' => 'approved', 'label' => 'Facility available'],
        $latestScheduleChange?->status === 'accepted' => ['state' => 'rescheduled', 'label' => 'Schedule rescheduled: waiting for facility confirmation'],
        default => ['state' => 'pending', 'label' => 'Waiting for facility confirmation'],
    };
    $workflowStepNotes = ['venue' => $venueStage['label']];
    $equipmentReviewers = collect($custodialEndorsements ?? [])->where('resource_type', 'Equipment custodian');
    if ($equipmentReviewers->isNotEmpty() && $request->status !== 'cancelled') {
        $reviewerNames = fn (string $state) => $equipmentReviewers->where('status', $state)->pluck('name')->unique()->implode(', ');
        $workflowStepNotes['equipment'] = collect([
            $reviewerNames('approved') !== '' ? 'Approved by ' . $reviewerNames('approved') : null,
            $reviewerNames('rejected') !== '' ? 'Declined by ' . $reviewerNames('rejected') : null,
            ! $equipmentStageComplete && $reviewerNames('pending') !== '' ? 'Waiting for ' . $reviewerNames('pending') : null,
        ])->filter()->implode(' · ');
    }
    if ($supplyOfficeReviewStatus === 'unavailable') {
        $workflowStepNotes['supply_office'] = 'Awaiting Supply Office coordination';
    }

    $workflowStatuses = [
        'submitted' => $isOutsiderWorkflow && $request->status === 'pending' && $request->isAwaitingIgpReview() ? 'pending' : 'approved',
        'supply_office' => $supplyOfficeReviewStatus === 'confirmed'
            ? 'approved'
            : ($supplyOfficeReviewStatus === 'unavailable' ? 'warning' : 'pending'),
        'venue' => $venueStage['state'],
        'equipment' => in_array($request->status, ['approved', 'completed'], true)
            ? 'approved'
            : ($request->equipment_status === 'rejected' ? 'rejected' : ($equipmentStageComplete ? 'approved' : 'pending')),
        'igp_coordination' => $outsiderConfirmed ? 'approved' : 'pending',
        'confirmed' => $outsiderConfirmed ? 'approved' : 'pending',
        'approval' => $request->status === 'approved' || $request->status === 'completed' || $outsiderFinalGranted
            ? 'approved'
            : ($request->status === 'rejected' && $request->venue_status !== 'rejected' && $request->equipment_status !== 'rejected' ? 'rejected' : 'pending'),
        'lifecycle' => $reservationLifecycleState === 'completed' ? 'approved' : 'pending',
    ];

    $currentWorkflowKey = match (true) {
        in_array($request->status, ['cancelled', 'expired'], true) => null,
        in_array($request->status, ['approved', 'completed'], true) => null, // approval workflow complete
        $request->status === 'rejected' && $request->venue_status === 'rejected' => 'venue',
        $request->status === 'rejected' && $hasAdditionalEquipment && $request->equipment_status === 'rejected' => 'equipment',
        $request->status === 'rejected' => 'approval',
        $request->venue_status !== 'approved' => 'venue',
        !$supplyOfficeReviewComplete => 'supply_office',
        $hasEquipmentReview && ! $equipmentStageComplete => 'equipment',
        default => 'approval',
    };
    $workflowStageLabel = match (true) {
        $request->status === 'cancelled' => 'Cancelled',
        $request->status === 'expired' => 'Expired',
        $pendingRevision !== null => 'Suggested New Schedule — Waiting for Response',
        $request->venue_status === 'needs_reschedule' => $venueStage['label'] === 'Rescheduling declined' ? 'Rescheduling Declined — Choose Another Schedule' : 'Awaiting Supply Office Coordination',
        $request->status === 'needs_reschedule' && $request->supply_office_review_status === 'unavailable' => 'Awaiting Supply Office Coordination — New Schedule Needed',
        $request->status === 'rejected' && $request->venue_status === 'rejected' => 'Rejected at Facility Review',
        $request->status === 'rejected' && $hasAdditionalEquipment && $request->equipment_status === 'rejected' => 'Rejected at Equipment Review',
        $request->status === 'rejected' => 'Rejected at Final Approval',
        $request->status === 'approved' || $request->status === 'completed' => $isOutsiderWorkflow ? 'Confirmed' : 'Approved',
        default => collect($workflowSteps)->firstWhere('key', $currentWorkflowKey)['label'] ?? 'Submitted',
    };
    $pendingEquipmentReviewers = collect($custodialEndorsementGroups ?? [])
        ->filter(fn ($group) => isset($group['roles'][\App\Support\CustodialEndorsements::EQUIPMENT])
            && ($group['role_status'][\App\Support\CustodialEndorsements::EQUIPMENT] ?? 'approved') !== 'approved')
        ->map(fn ($group) => $group['name'] . ' (' . collect($group['roles'][\App\Support\CustodialEndorsements::EQUIPMENT])
            ->where('status', '!=', 'approved')->pluck('label')->implode(', ') . ')')
        ->implode('; ');
    $pendingRevisionRequesterResponse = $pendingRevisionResponses[(string) $request->requested_by_id] ?? 'pending';
    $pendingRevisionResponderNames = $pendingRevisionUsers->pluck('name')->implode(', ');
    $workflowNextAction = match (true) {
        $request->status === 'cancelled' => 'No further workflow action is required.',
        $request->status === 'expired' => 'The request expired before it was approved. Submit a new request for another date.',
        $request->status === 'rejected' => 'The workflow has ended because this request was rejected.',
        in_array($request->status, ['approved', 'completed'], true) => 'The approval workflow is complete.',
        $pendingRevision && ! in_array($pendingRevisionRequesterResponse, ['accepted', 'not_required'], true) => 'The requestor needs to review the suggested schedule.',
        $pendingRevision && $pendingRevisionResponderNames !== '' => 'Waiting for proposal confirmation from: ' . $pendingRevisionResponderNames . '.',
        $pendingRevision => 'Proposal responses are complete; the schedule review will continue.',
        $request->status === 'needs_reschedule' => 'The requestor needs to update the schedule and resubmit for facility review.',
        $request->venue_status === 'needs_reschedule' || $request->supply_office_review_status === 'unavailable' => 'The requestor needs to coordinate an alternative schedule before review can continue.',
        $request->venue_status !== 'approved' => 'Waiting for the assigned facility custodian to confirm availability.',
        ! $supplyOfficeReviewComplete => 'Waiting for Supply Office availability review.',
        $hasEquipmentReview && ! $equipmentStageComplete => 'Waiting for Equipment Custodian endorsement'
            . ($pendingEquipmentReviewers !== '' ? ': ' . $pendingEquipmentReviewers : '') . '.',
        default => 'Waiting for the designated Supply Office approver to make the final decision.',
    };
    // B / DEC15-001 §5: outsider inquiries also spend time with IGP.
    if ($request->status === 'pending' && $request->isOutsiderInquiry()) {
        if ($request->isAwaitingIgpReview()) {
            $currentWorkflowKey = 'submitted';
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'Waiting for IGP to review the inquiry and forward it to the facility custodian.';
        } elseif ($outsiderFinalGranted && $request->outsider_stage === 'approved') {
            $currentWorkflowKey = 'igp_coordination';
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'Final Approval granted, subject to requirements. Waiting for IGP to send the Request Letter Submission Instructions.';
        } elseif ($outsiderFinalGranted) {
            $currentWorkflowKey = 'igp_coordination';
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'The client completes the Request Letter requirements with IGP; IGP confirms the reservation once they are verified.';
        } elseif ($request->outsider_stage === 'approved' && $currentWorkflowKey === 'approval') {
            // Approved under the earlier order: IGP coordinates, then the Supply Office gives Final Approval.
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'Waiting for IGP to send the Request Letter Submission Instructions; the Supply Office then gives the Final Approval.';
        } elseif ($request->outsider_stage === 'igp_coordination' && $currentWorkflowKey === 'approval') {
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'The client completes the Request Letter requirements with IGP; the Supply Office then gives the Final Approval.';
        } elseif ($currentWorkflowKey === 'approval') {
            $workflowStageLabel = $request->outsiderStageLabel();
            $workflowNextAction = 'Waiting for Final Approval by the PIT Supply Office Admin, subject to requirements.';
        }
    }
    $requestDateLabel = $request->date_requested ? \Carbon\Carbon::parse($request->date_requested)->format('M j, Y') : 'N/A';
    $lastUpdatedLabel = $request->updated_at ? \Carbon\Carbon::parse($request->updated_at)->format('M j, Y \a\t g:i A') : null;
    $proposalFilename = $request->activity_proposal_file ?: $request->proposal_file;
    $isOutsiderRequest = $request->requester?->isOutsider() ?? false;
    $requestDocuments = [];
    // DEC16-01: the outsider's Request Letter, submitted with the inquiry.
    if (\App\Models\FacilityRequest::requestLetterEnabled() && $request->request_letter_file) {
        $requestDocuments[] = [
            'type' => 'request_letter',
            'label' => 'Request Letter',
            'filename' => $request->request_letter_file,
            'is_pdf' => strtolower(pathinfo((string) $request->request_letter_file, PATHINFO_EXTENSION)) === 'pdf',
        ];
    }
    // FIX-03: the Activity Proposal is shown once, in its own section (not here).
    if ($proposalFilename && ! (\App\Services\ActivityProposals::enabled() && $request->activity_proposal_file)) {
        $requestDocuments[] = [
            'type' => 'proposal',
            'label' => 'Activity Proposal',
            'filename' => $proposalFilename,
            'is_pdf' => strtolower(pathinfo((string) $proposalFilename, PATHINFO_EXTENSION)) === 'pdf',
        ];
    }
    if ($request->igp_receipt_file) {
        $requestDocuments[] = [
            'type' => 'receipt',
            'label' => 'Requirements Document',
            'filename' => $request->igp_receipt_file,
            'is_pdf' => strtolower(pathinfo((string) $request->igp_receipt_file, PATHINFO_EXTENSION)) === 'pdf',
        ];
    }
    $venueScheduleSummaries = $request->getVenueScheduleSummaries();
    // Follow-up fixes: the stored "Provided with venue" rows (venue => [item => quantity]),
    // or the venue's list for requests saved before they were stored.
    $venueIncludedEquipment = $request->getProvidedEquipmentByVenue();
    if ($venueIncludedEquipment === []) {
        foreach ($venueNames as $venueName) {
            $defaultEquipment = \App\Services\VenueEquipmentPolicy::providedEquipment($venueName);
            if ($defaultEquipment !== []) {
                $venueIncludedEquipment[$venueName] = $defaultEquipment;
            }
        }
    }
    $equipmentQuantities = $request->getEquipmentQuantities();
    $requestPriorityLabel = match (strtolower((string) ($request->priority ?? 'regular'))) {
        'institutional' => 'Institutional',
        'regular' => 'Regular',
        default => ucfirst(str_replace('_', ' ', (string) ($request->priority ?? 'regular'))),
    };
    $approvalTone = 'amber';
    $approverTone = 'amber';
    $currentApprover = 'Facility Custodian';
    $nextStep = 'Facility Review';
    $approvalTitle = 'Pending Facility Custodian Approval';
    $approvalBody = 'The facility custodian is still reviewing this reservation request.';
    $approvalTimestamp = null;
    $approvalActorName = null;
    $approvalActorRole = null;
    $approvalStatusLabel = 'Reservation approval status';

    $formatApprovalDate = function ($timestamp) {
        return $timestamp ? \Carbon\Carbon::parse($timestamp)->format('M j, Y, g:i A') : null;
    };

    if ($request->status === 'cancelled') {
        $approvalTitle = 'Reservation cancelled';
        $approvalBody = 'This reservation request was cancelled';
        $cancellation = $request->histories()->where('action', 'cancelled')->latest('occurred_at')->first();
        $cancellationActor = $cancellation?->user?->name ?? 'the requestor';
        $cancellationDate = $formatApprovalDate($cancellation?->occurred_at);
        $approvalBody .= ' by ' . $cancellationActor
            . ($cancellationDate ? ' on ' . $cancellationDate : '')
            . '. No further approval is required.';
        $approvalTone = 'slate';
        $approvalStatusLabel = 'Reservation status';
        $currentApprover = null;
        $nextStep = null;
    } elseif (in_array($request->status, ['approved', 'completed'], true)) {
        $approvalTitle = 'Reservation approved';
        $approvalTone = 'emerald';
        $currentApprover = 'Supply Office';
        $nextStep = null;
        $latestApproval = $request->histories()->whereIn('action', ['final_approved', 'approved'])->latest('occurred_at')->first();
        $approvalActor = $latestApproval?->user ?? $request->approvedBy()->first();
        $approvalActorName = $approvalActor?->name ?? ($request->approved_by ?: 'Supply Office');
        $approvalActorRole = $approvalActor?->role_label ?? 'Supply Office';
        $approvalTimestamp = $latestApproval?->occurred_at ?? $request->approved_date;
        // FIX-01-DEC: consistent wording; the approving user is kept below it.
        $approvalBody = \App\Support\RequestStatusSummary::approvalSentence($request)
            . ($approvalActorName && $approvalActorName !== 'Supply Office' ? ' Final approver: ' . $approvalActorName . '.' : '');
    } elseif ($request->status === 'rejected') {
        $approvalTitle = 'Reservation rejected';
        $approvalTone = 'rose';
        $nextStep = null;
        $latestRejection = $request->histories()
            ->whereIn('action', ['venue_status_rejected', 'equipment_status_rejected', 'final_rejected', 'rejected'])
            ->latest('occurred_at')
            ->first();
        $rejectedStage = match ($latestRejection?->action) {
            'venue_status_rejected' => 'venue',
            'equipment_status_rejected' => 'equipment',
            'final_rejected', 'rejected' => 'final',
            default => $request->venue_status === 'rejected'
                ? 'venue'
                : ($request->equipment_status === 'rejected' ? 'equipment' : 'final'),
        };
        $approvalActor = $latestRejection?->user;
        $approvalActorName = $approvalActor?->name ?? match ($rejectedStage) {
            'venue' => 'Facility Custodian',
            'equipment' => 'Equipment Custodian',
            default => 'Supply Office',
        };
        $approvalActorRole = $approvalActor?->role_label ?? match ($rejectedStage) {
            'venue' => 'Facility Custodian',
            'equipment' => 'Equipment Custodian',
            default => 'Supply Office',
        };
        $currentApprover = match ($rejectedStage) {
            'venue' => 'Facility Custodian',
            'equipment' => 'Equipment Custodian',
            default => 'Supply Office',
        };
        $approvalTimestamp = $latestRejection?->occurred_at ?? $request->updated_at;
        $rejectionStageLabel = match ($rejectedStage) {
            'venue' => 'Facility Review',
            'equipment' => 'Equipment Review',
            default => 'Final Approval',
        };
        $approvalTitle = 'Reservation rejected at ' . $rejectionStageLabel;
        $approvalBody = 'This reservation request was rejected by ' . $approvalActorName
            . ' (' . $approvalActorRole . ') on ' . $formatApprovalDate($approvalTimestamp) . '.';
    } elseif ($request->venue_status === 'needs_reschedule') {
        $approvalTitle = 'Facility unavailable — schedule coordination needed';
        $approvalBody = 'The facility custodian could not confirm the requested schedule. The Supply Office will coordinate an available alternative with you. No custodian approvals have started.';
        $approvalTone = 'rose';
        $currentApprover = 'Supply Office';
        $nextStep = 'Schedule Coordination';
    } elseif ($request->status === 'pending' && $request->isAwaitingIgpReview()) {
        $approvalTitle = 'IGP is reviewing your inquiry';
        $approvalBody = 'IGP checks the inquiry details, then forwards it to the facility custodian to check availability.';
        $approvalTone = 'amber';
        $currentApprover = 'IGP';
        $nextStep = 'IGP Review';
    } elseif ($request->status === 'pending' && $request->awaitingOutsiderFinalApproval()) {
        $approvalTitle = 'Availability verified';
        $approvalBody = 'The Supply Office verified the facility and schedule. The PIT Supply Office Admin gives the Final Approval next, subject to requirements.';
        $approvalTone = 'amber';
        $currentApprover = 'PIT Supply Office Admin';
        $nextStep = 'Final Approval';
    } elseif ($request->status === 'pending' && in_array($request->outsider_stage, \App\Models\FacilityRequest::OUTSIDER_HOLD_STAGES, true)) {
        $outsiderGranted = $request->outsiderFinalApprovalGranted();
        $approvalTitle = $request->outsider_stage === 'approved'
            ? ($outsiderGranted ? 'Final Approval granted, subject to requirements' : 'Approved, subject to requirements')
            : 'Complete the Request Letter requirements with IGP';
        $approvalBody = $request->outsider_stage === 'approved'
            ? 'IGP will send you the Request Letter Submission Instructions. The reservation is confirmed only after the requirements are completed and verified.'
            : 'IGP has sent the Request Letter Submission Instructions. '
                . ($outsiderGranted
                    ? 'The reservation is confirmed once IGP verifies that the requirements are complete.'
                    : 'Once they are completed, the Supply Office gives the Final Approval.');
        $approvalTone = 'amber';
        $currentApprover = $request->outsider_stage === 'approved' ? 'IGP' : 'Client and IGP';
        $nextStep = $outsiderGranted ? 'Confirmation' : 'Final Approval';
    } elseif (
        $request->status === 'pending'
        && $request->venue_status === 'pending'
    ) {
        $approvalTitle = 'Facility is checking your schedule';
        $approvalBody = 'The facility custodian is checking whether the selected facility is available for your requested date and time.';
        $approvalTone = 'amber';
        $currentApprover = 'Facility Custodian';
        $nextStep = 'Facility Check';
    } elseif (
        $request->status === 'pending'
        && $request->supply_office_review_status === 'pending'
    ) {
        $approvalTitle = 'Supply Office is checking your schedule';
        $approvalBody = !empty($additionalEquipmentItems)
            ? 'The facility custodian confirmed the facility. The Supply Office is rechecking the facility and requested equipment before custodian approvals begin.'
            : 'The facility custodian confirmed the facility. The Supply Office is performing the final availability check before final approval.';
        $approvalTone = 'amber';
        $currentApprover = 'Supply Office';
        $nextStep = 'Supply Office Check';
    } elseif (
        $request->status === 'pending'
        && $request->supply_office_review_status === 'unavailable'
    ) {
        $approvalTitle = 'Schedule change needed';
        $approvalBody = $request->supply_office_review_notes ?: 'The Supply Office found the requested schedule unavailable. Coordinate a new schedule before custodians can review.';
        $approvalTone = 'rose';
        $currentApprover = 'Supply Office';
        $nextStep = 'Schedule Coordination';
    } elseif ($request->venue_status === 'approved' && $request->equipment_status === 'approved') {
        $approvalTitle = 'Pending Final Approval';
        $approvalBody = 'The request has passed facility and equipment review and is awaiting final approval.';
        $approvalTone = 'amber';
        $currentApprover = 'Supply Office';
        $nextStep = 'Final Approval';
    } elseif ($request->status === 'pending' && $request->venue_status === 'approved' && $request->supply_office_review_status === 'confirmed' && $request->equipment_status === 'rejected') {
        $approvalTitle = 'Equipment declined';
        $approvalBody = 'An equipment custodian declined some of the requested equipment' . ($request->equipment_notes ? ': ' . $request->equipment_notes : '.') . ' The request is not rejected; the Supply Office will decide how to proceed.';
        $approvalTone = 'amber';
        $currentApprover = 'Supply Office';
        $nextStep = 'Supply Office Decision';
    } elseif ($request->venue_status === 'approved' && $request->supply_office_review_status === 'confirmed') {
        $approvalTitle = $hasAdditionalEquipment ? 'Pending Equipment Custodian Approval' : 'Pending Final Approval';
        $approvalBody = $hasAdditionalEquipment
            ? 'The facility custodian and Supply Office confirmed availability. The assigned equipment custodian is now reviewing this request.'
            : 'Facility availability is confirmed and the request is awaiting final approval.';
        $approvalTone = 'amber';
        $currentApprover = $hasAdditionalEquipment ? 'Equipment Custodian' : 'Supply Office';
        $nextStep = $hasAdditionalEquipment ? 'Equipment Review' : 'Final Approval';
    } elseif ($request->equipment_status === 'approved') {
        $approvalTitle = 'Pending Facility Custodian Approval';
        $approvalBody = 'The equipment has been approved and the facility custodian is still reviewing this request.';
        $approvalTone = 'amber';
        $currentApprover = 'Facility Custodian';
        $nextStep = 'Facility Review';
    } elseif ($request->venue_status === 'rejected' || $request->equipment_status === 'rejected') {
        $approvalTitle = 'Reservation changes requested';
        $approvalBody = 'A custodian requested changes before this reservation can proceed.';
        $approvalTone = 'rose';
        $currentApprover = 'Custodian';
        $nextStep = 'Respond to revision';
    }

    $approverTone = $approvalTone;
    $hasUrgentConflict = (bool) ($request->is_emergency && $request->venue_status === 'approved' && $request->status === 'pending');
    $pendingChangeRequest = $request->requestChangeRequests()->where('status', 'pending')->latest()->first();
    $hasCustodianApproval = $request->status === 'pending' && ($request->venue_status === 'approved' || $request->equipment_status === 'approved');
    $pendingCustodianNames = $request->supply_office_review_status === 'confirmed'
        ? collect($custodialEndorsements ?? [])
            ->where('status', 'pending')
            ->pluck('name')
            ->unique()
            ->implode(', ')
        : '';

    // Additional Part 2: only the decisions that apply to this reservation.
    $supplyDecisions = auth()->check() && auth()->user()->isFinalApprover() && in_array($request->status, ['pending', 'approved', 'needs_reschedule'], true)
        ? app(\App\Services\SupplyOfficeDecisions::class)->actionsFor($request)
        : null;
    $urgentApprovedOverlaps = $request->is_emergency && $request->status === 'pending'
        ? app(\App\Services\AvailabilityService::class)->getApprovedVenueConflicts($request)
        : collect();
    $adminVenuePending = $request->status === 'pending' && $request->venue_status === 'pending';
    $adminSupplyPending = $request->status === 'pending'
        && $request->venue_status === 'approved'
        && $request->supply_office_review_status === 'pending';
    $adminEquipmentPending = $request->status === 'pending'
        && $request->venue_status === 'approved'
        && $request->supply_office_review_status === 'confirmed'
        && $hasEquipmentReview
        && ($request->equipment_status !== 'approved' || ! $equipmentStageComplete);
    // FIX-004-DEC11: Final Approval is offered only when the endorsement records are complete too.
    $adminFinalReady = $request->status === 'pending'
        && $request->venue_status === 'approved'
        && $request->supply_office_review_status === 'confirmed'
        && $request->equipment_status === 'approved'
        && $equipmentStageComplete
        && !$pendingChangeRequest;
    // DEC15-001 §5: why an outsider inquiry cannot get Final Approval now (null when it can).
    $adminOutsiderBlocker = $adminFinalReady && $request->isOutsiderInquiry()
        ? $request->outsiderFinalApprovalBlocker()
        : null;
    $adminAwaitingVerification = $adminFinalReady
        && $request->requester
        && ! $request->requester->isVerified();

    $venueConfirmationHistory = $request->histories()
        ->where('action', 'custodian_endorsed')
        ->where(fn ($q) => $q->where('detail', 'like', 'Facility Availability confirmed by%')->orWhere('detail', 'like', 'Venue Availability confirmed by%'))
        ->latest('occurred_at')
        ->first();
    $supplyConfirmationHistory = $request->histories()
        ->where('action', 'availability_confirmed')
        ->latest('occurred_at')
        ->first();
@endphp

@section('content')
@php $errors = $errors ?? new \Illuminate\Support\ViewErrorBag(); @endphp

<div class="request-details-stack">

    {{-- Header --}}
    <div style="margin-bottom: 24px !important;" class="rounded-[32px] border border-slate-200 bg-white p-6 shadow-[0_20px_60px_rgba(15,23,42,0.08)] sm:p-8">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div class="flex items-center gap-4">
                @php $backNavigation = $backNavigation ?? \App\Support\BackNavigation::fallback(auth()->user()); @endphp
                <a href="{{ $backNavigation['url'] }}" data-back-link aria-label="Back to {{ $backNavigation['label'] }}" title="Back to {{ $backNavigation['label'] }}" class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-100">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                    </svg>
                    Back<span class="hidden sm:inline">&nbsp;to {{ $backNavigation['label'] }}</span>
                </a>
                @can('print', $request)
                    <button type="button" data-print-url="{{ route('request.print', $request->id) }}" class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50" onclick="window.open(this.dataset.printUrl, '_blank', 'width=1200,height=900')">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-3a2 2 0 00-2-2h-2M7 17H5a2 2 0 01-2-2v-3a2 2 0 012-2h2m10 0V7a2 2 0 00-2-2H9a2 2 0 00-2 2v3m10 0H7"/></svg>
                        @if($request->status === 'approved')
                            Print Final Request
                        @else
                            Preview{{ $request->status === 'pending' ? ' (Pending)' : ' Request' }}
                        @endif
                    </button>
                @endcan
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.25em] text-emerald-600">Request tracking</p>
                    <h1 class="mt-1 text-2xl font-semibold text-slate-900">Request Details</h1>
                </div>
            </div>
            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                <span class="inline-flex items-center rounded-full bg-slate-100 px-3 py-1 text-sm font-semibold text-slate-700 ring-1 ring-slate-200">
                    {{ $request->control_number }}
                </span>
                @if($hasUrgentConflict)
                    <span class="inline-flex items-center rounded-full bg-red-100 px-3 py-1 text-sm font-semibold text-red-700 ring-1 ring-red-200">
                        🔴 URGENT CONFLICT
                    </span>
                @endif
                <span class="inline-flex items-center rounded-full px-3 py-1 text-sm font-semibold ring-1 ring-inset
                    {{ $overallStatusTone === 'emerald' ? 'bg-emerald-100 text-emerald-700 ring-emerald-200' : ($overallStatusTone === 'rose' ? 'bg-rose-100 text-rose-700 ring-rose-200' : ($overallStatusTone === 'sky' ? 'bg-sky-100 text-sky-700 ring-sky-200' : ($overallStatusTone === 'slate' ? 'bg-slate-200 text-slate-700 ring-slate-300' : 'bg-amber-100 text-amber-700 ring-amber-200'))) }}">
                    {{ $requestStatusLabel }}
                </span>
            </div>
        </div>

        @if($hasUrgentConflict)
            <div class="mt-6 rounded-[24px] border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 sm:p-5">
                <div class="font-semibold">This urgent Institute request overlaps an existing approved reservation.</div>
                <div class="mt-2">If approved, the existing reservation may need administrative rescheduling. The system will not automatically cancel or replace the original reservation.</div>
            </div>
        @endif

        <div class="mt-6 rounded-[24px] border border-slate-200 bg-slate-50 p-4 sm:p-5">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500">Workflow progress</p>
                    <p class="mt-1 text-sm font-semibold text-slate-700">Current stage: {{ $workflowStageLabel }}</p>
                    <p class="mt-1 text-sm text-slate-600"><span class="font-semibold">Next action:</span> {{ $workflowNextAction }}</p>
                    @if($lastUpdatedLabel)
                        <p class="mt-1 text-xs text-slate-500">Last updated {{ $lastUpdatedLabel }}</p>
                    @endif
                </div>
            </div>
            @if($request->status === 'cancelled')
                <p class="mt-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600">This request was cancelled, so the approval workflow has ended.</p>
            @elseif($request->status === 'expired')
                <p class="mt-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600" data-approval-cutoff>This request expired: its start time passed before it was approved. It can no longer be approved.</p>
            @else
                @if($approvalCutoffReason)
                    <p class="mt-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900" role="status" data-approval-cutoff>{{ $approvalCutoffReason }}</p>
                @endif
                <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 {{ match (count($workflowSteps)) { 7 => 'lg:grid-cols-7', 6 => 'lg:grid-cols-6', 5 => 'lg:grid-cols-5', default => 'lg:grid-cols-4' } }}" data-workflow-steps="{{ count($workflowSteps) }}">
                    @foreach($workflowSteps as $index => $step)
                        @php
                            $stepStatus = $workflowStatuses[$step['key']] ?? 'pending';
                            $isCurrent = $step['key'] === $currentWorkflowKey;
                            $stepIcon = match ($stepStatus) {
                                'rejected' => '✕',
                                'approved' => '✓',
                                'warning' => '⚠',
                                'rescheduled' => '📅',
                                default => $isCurrent ? '◉' : '🕐',
                            };
                            $stepTone = match ($stepStatus) {
                                'rejected' => 'rose',
                                'approved' => 'emerald',
                                'warning' => 'amber',
                                'rescheduled' => 'sky',
                                default => $isCurrent ? 'amber' : 'slate',
                            };
                            $stepNote = $workflowStepNotes[$step['key']] ?? null;
                        @endphp
                        <div class="rounded-2xl border border-slate-200 bg-white p-3 text-center shadow-sm" data-step="{{ $step['key'] }}" data-step-status="{{ $stepStatus }}">
                            <div class="mx-auto flex h-8 w-8 items-center justify-center rounded-full text-lg {{ $stepTone === 'emerald' ? 'bg-emerald-100 text-emerald-700' : ($stepTone === 'rose' ? 'bg-rose-100 text-rose-700' : ($stepTone === 'amber' ? 'bg-amber-100 text-amber-700' : ($stepTone === 'sky' ? 'bg-sky-100 text-sky-700' : 'bg-slate-100 text-slate-500'))) }}" aria-label="{{ $stepStatus }}">
                                {{ $stepIcon }}
                            </div>
                            <p class="mt-2 text-sm font-semibold text-slate-800">{{ $step['label'] }}</p>
                            @if($stepNote)
                                <p class="mt-1 text-xs {{ $stepTone === 'rose' ? 'text-rose-700' : ($stepTone === 'emerald' ? 'text-emerald-700' : ($stepTone === 'sky' ? 'text-sky-700' : 'text-amber-800')) }}" data-step-note="{{ $step['key'] }}">{{ $stepNote }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- QA-4: every suggested new schedule and what happened to it. --}}
        @if($scheduleChanges->isNotEmpty())
            <section class="mt-5 rounded-[24px] border border-slate-200 bg-white p-4 sm:p-5" aria-labelledby="schedule-changes-title" data-schedule-changes>
                <h2 id="schedule-changes-title" class="text-base font-semibold text-slate-900">Schedule changes</h2>
                <ol class="mt-3 space-y-3">
                    @foreach($scheduleChanges as $change)
                        @php
                            $changeOutcome = match ($change->status) {
                                'pending' => ['Waiting for response', 'bg-sky-50 text-sky-800 ring-sky-200'],
                                'accepted', 'approved' => ['Accepted', 'bg-emerald-50 text-emerald-800 ring-emerald-200'],
                                'rejected', 'declined' => ['Declined', 'bg-amber-50 text-amber-800 ring-amber-200'],
                                'expired' => ['Expired without a response', 'bg-slate-100 text-slate-700 ring-slate-200'],
                                default => [ucfirst((string) $change->status), 'bg-slate-100 text-slate-700 ring-slate-200'],
                            };
                            $scheduleText = function ($startDate, $endDate, $startTime, $endTime, $venues): string {
                                $dates = $startDate ? \Carbon\Carbon::parse($startDate)->format('M j, Y') : '—';
                                if ($endDate && \Carbon\Carbon::parse($endDate)->toDateString() !== \Carbon\Carbon::parse($startDate)->toDateString()) {
                                    $dates .= ' – ' . \Carbon\Carbon::parse($endDate)->format('M j, Y');
                                }
                                $times = $startTime && $endTime
                                    ? \Carbon\Carbon::parse($startTime)->format('g:i A') . ' – ' . \Carbon\Carbon::parse($endTime)->format('g:i A')
                                    : '';

                                return trim($dates . ($times ? ', ' . $times : '') . (is_array($venues) && $venues !== [] ? ' · ' . implode(', ', $venues) : ''));
                            };
                        @endphp
                        <li class="rounded-2xl border border-slate-200 p-3 text-sm">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-medium text-slate-900">Suggested {{ $change->created_at?->format('M j, Y g:i A') }}{{ $change->revisedBy ? ' by ' . $change->revisedBy->name : '' }}</span>
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $changeOutcome[1] }}">{{ $changeOutcome[0] }}</span>
                            </div>
                            <p class="mt-2 text-slate-600">From: {{ $scheduleText($change->old_start_date, $change->old_end_date, $change->old_start_time, $change->old_end_time, $change->old_venue) }}</p>
                            <p class="text-slate-900">To: {{ $scheduleText($change->new_start_date, $change->new_end_date, $change->new_start_time, $change->new_end_time, $change->new_venue) }}</p>
                            @if($change->revision_reason)
                                <p class="mt-1 text-xs text-slate-500">Reason: {{ $change->revision_reason }}</p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

        @if($hasAdditionalEquipment && $request->status === 'approved')
            <section class="mt-5 rounded-[24px] border border-amber-200 bg-amber-50 p-4 sm:p-5" aria-labelledby="equipment-return-progress-title">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="equipment-return-progress-title" class="text-base font-semibold text-amber-950">Equipment return</h2>
                    <span class="rounded-full bg-white px-3 py-1 text-xs font-semibold text-amber-900 ring-1 ring-amber-200" data-equipment-return-status>{{ $statusSummary['equipment']['label'] }}</span>
                </div>
                <p class="mt-1 text-sm text-amber-900">Post-event accountability, separate from the reservation approval. Missing and damaged equipment must be accounted for; damaged equipment is not lent out again. Units are marked Missing only when a custodian records them as missing.</p>
                <div class="mt-3 overflow-x-auto rounded-xl border border-amber-100 bg-white">
                    <table class="min-w-full text-left text-sm text-slate-800" data-equipment-return-table>
                        <thead class="border-b border-amber-100 text-xs uppercase tracking-wide text-slate-500">
                            <tr><th class="px-3 py-2 font-semibold">Item</th><th class="px-3 py-2 font-semibold">Quantity</th><th class="px-3 py-2 font-semibold">Returned</th><th class="px-3 py-2 font-semibold">Outstanding</th><th class="px-3 py-2 font-semibold">Status</th></tr>
                        </thead>
                        <tbody class="divide-y divide-amber-50">
                            @foreach($statusSummary['equipment']['items'] as $returnItem)
                                <tr>
                                    <td class="px-3 py-2 font-medium">{{ $returnItem['name'] }}</td>
                                    <td class="px-3 py-2">{{ $returnItem['quantity'] }}</td>
                                    <td class="px-3 py-2">{{ $returnItem['returned'] }}@if($returnItem['damaged'] > 0) <span class="text-xs text-rose-700">({{ $returnItem['damaged'] }} damaged)</span>@endif</td>
                                    <td class="px-3 py-2">{{ $returnItem['outstanding'] }}@if($returnItem['missing'] > 0) <span class="text-xs text-rose-700">({{ $returnItem['missing'] }} missing)</span>@endif</td>
                                    <td class="px-3 py-2"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ match ($returnItem['status']) { 'Returned' => 'bg-emerald-100 text-emerald-800', 'Pending Return' => 'bg-amber-100 text-amber-900', default => 'bg-rose-100 text-rose-800' } }}">{{ $returnItem['status'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if($canRecordEquipmentReturn && $returnFormItems !== [])
                    @can('returnEquipment', $request)
                        <form method="POST" action="{{ route('custodian.return', $request->id) }}" class="mt-5 rounded-2xl border border-amber-200 bg-white p-4" data-return-record-form data-show-loading="true">
                            @csrf
                            <h3 class="font-semibold text-slate-900">Record equipment return</h3>
                            <p class="mt-1 text-sm text-slate-600">Only equipment issued on this reservation and assigned to you is listed. Enter cumulative quantities; you can save a partial return and update it later.</p>
                            @if(isset($errors) && $errors->has('return'))
                                <p class="mt-3 rounded-xl bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $errors->first('return') }}</p>
                            @endif
                            <div class="mt-4 space-y-4">
                                @foreach($returnFormItems as $equipmentId => $item)
                                    @php
                                        $maxReturned = max($item['returned'], $item['max_accountable'] - $item['missing']);
                                        $maxMissing = max($item['missing'], $item['max_accountable'] - $item['returned']);
                                    @endphp
                                    <fieldset class="rounded-xl border border-slate-200 p-3" data-return-item="{{ $equipmentId }}">
                                        <legend class="px-1 text-sm font-semibold text-slate-800">{{ $item['name'] }}</legend>
                                        <dl class="mb-3 grid grid-cols-3 gap-2 text-center text-xs">
                                            <div class="rounded-lg bg-slate-50 px-2 py-1.5"><dt class="text-slate-500">Issued</dt><dd class="text-sm font-semibold text-slate-900">{{ $item['issued'] }}</dd></div>
                                            <div class="rounded-lg bg-slate-50 px-2 py-1.5"><dt class="text-slate-500">Already accounted</dt><dd class="text-sm font-semibold text-slate-900">{{ $item['issued'] - $item['max_accountable'] + $item['returned'] + $item['missing'] }}</dd></div>
                                            <div class="rounded-lg bg-amber-50 px-2 py-1.5 ring-1 ring-amber-200"><dt class="text-amber-800">Available to return</dt><dd class="text-sm font-semibold text-amber-950" data-available-to-return>{{ $item['outstanding'] }}</dd></div>
                                        </dl>
                                        <div class="grid gap-3 sm:grid-cols-3">
                                            <label class="text-xs font-medium text-slate-600">
                                                Returned (cumulative, {{ $item['returned'] }}–{{ $maxReturned }})
                                                <input type="number" name="equipment[{{ $equipmentId }}]" min="{{ $item['returned'] }}" max="{{ $maxReturned }}" step="1" value="{{ old('equipment.' . $equipmentId, $item['returned']) }}" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                            </label>
                                            <label class="text-xs font-medium text-slate-600">
                                                Damaged (included above)
                                                <input type="number" name="damaged_quantity[{{ $equipmentId }}]" min="{{ $item['damaged'] }}" max="{{ $maxReturned }}" step="1" value="{{ old('damaged_quantity.' . $equipmentId, $item['damaged']) }}" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                            </label>
                                            <label class="text-xs font-medium text-slate-600">
                                                Missing (cumulative, {{ $item['missing'] }}–{{ $maxMissing }})
                                                <input type="number" name="missing_quantity[{{ $equipmentId }}]" min="{{ $item['missing'] }}" max="{{ $maxMissing }}" step="1" value="{{ old('missing_quantity.' . $equipmentId, $item['missing']) }}" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                            </label>
                                        </div>
                                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                            <label class="text-xs font-medium text-slate-600">
                                                Damage remarks
                                                <input type="text" name="damage_remarks[{{ $equipmentId }}]" value="{{ old('damage_remarks.' . $equipmentId) }}" maxlength="500" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                            </label>
                                            <label class="text-xs font-medium text-slate-600">
                                                Missing-item remarks
                                                <input type="text" name="missing_remarks[{{ $equipmentId }}]" value="{{ old('missing_remarks.' . $equipmentId) }}" maxlength="500" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                            </label>
                                        </div>
                                    </fieldset>
                                @endforeach
                            </div>
                            <label class="mt-4 block text-xs font-medium text-slate-600">
                                Notes
                                <textarea name="notes" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border-slate-300 text-sm">{{ old('notes') }}</textarea>
                            </label>
                            <button type="submit" class="mt-4 inline-flex items-center rounded-full bg-emerald-700 px-4 py-2 text-sm font-semibold text-white transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-60">Save return record</button>
                        </form>
                    @endcan
                @elseif($canRecordEquipmentReturn && $returnableForCustodian !== [])
                    <p class="mt-3 text-sm text-amber-900" data-nothing-to-return>Everything issued to you on this reservation has been returned or recorded as missing. Nothing remains to return.</p>
                @elseif($canRecordEquipmentReturn)
                    <p class="mt-3 text-sm text-amber-900">The equipment issued on this reservation is assigned to another custodian.</p>
                @endif
            </section>
        @endif
    </div>

    @if($pendingRevision && $currentUser && in_array((int) $currentUser->id, array_map('intval', $pendingRevision->affected_user_ids ?? [$request->requested_by_id]), true))
        @php
            $revisionResponses = $pendingRevisionResponses;
            $currentRevisionResponse = $revisionResponses[(string) $currentUser->id] ?? 'pending';
            $proposalAuthor = $pendingRevision->revisedBy;
            $requestorRevisionResponse = $revisionResponses[(string) $request->requested_by_id] ?? 'pending';
            $requestorHasResponded = in_array($requestorRevisionResponse, ['accepted', 'not_required'], true);
            $pendingResponseCount = collect($pendingRevision->affected_user_ids ?? [$request->requested_by_id])
                ->filter(fn ($userId): bool => ($revisionResponses[(string) $userId] ?? 'pending') === 'pending')
                ->count();
            $currentUserMustRespond = $currentRevisionResponse === 'pending'
                && ! ($pendingRevision->memorandum_priority
                    && (int) $currentUser->id === (int) $request->requested_by_id
                    && ! $currentUser->isCustodian());
            $currentUserCanRespond = $currentUserMustRespond
                && ((int) $currentUser->id === (int) $request->requested_by_id || $requestorHasResponded);
            $proposedVenuesForCustodian = $currentUser->isCustodianVenue()
                ? \App\Models\Venue::query()
                    ->whereIn('name', $pendingRevision->new_venue ?? [])
                    ->where('custodian_id', $currentUser->id)
                    ->pluck('name')
                : collect();
        @endphp
        <section id="schedule-proposal" style="margin-bottom: 24px !important; scroll-margin-top: 96px;" class="rounded-3xl border border-amber-200 bg-amber-50 p-5 shadow-sm" aria-labelledby="schedule-proposal-title">
            <div class="flex items-start gap-3">
                <div class="min-w-0 flex-1">
                    <h2 id="schedule-proposal-title" class="text-lg font-semibold text-amber-950">Suggested new schedule</h2>
                    <p class="mt-1 text-sm text-amber-900">
                        @if($proposalAuthor)
                            Suggested by {{ $proposalAuthor->name }} ({{ $proposalAuthor->role_label }}).
                        @else
                            A reservation change was proposed.
                        @endif
                        {{ $request->status === 'approved'
                            ? 'The approved reservation remains unchanged until required responses are received.'
                            : 'The current request schedule remains unchanged until required responses are received.' }}
                    </p>
                </div>
                <span class="shrink-0 rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900">{{ $currentUserMustRespond ? 'Your response needed' : 'Notice' }}</span>
            </div>
            <dl class="mt-4 grid gap-3 rounded-2xl border border-amber-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div>
                    <dt class="font-medium text-slate-500">Proposed date</dt>
                    <dd class="mt-1 text-slate-900">{{ $pendingRevision->new_start_date?->format('M j, Y') }}@if($pendingRevision->new_end_date && $pendingRevision->new_end_date->toDateString() !== $pendingRevision->new_start_date?->toDateString()) – {{ $pendingRevision->new_end_date->format('M j, Y') }}@endif</dd>
                </div>
                <div>
                    <dt class="font-medium text-slate-500">Proposed time</dt>
                    <dd class="mt-1 text-slate-900">{{ $pendingRevision->new_start_time ? \Illuminate\Support\Carbon::parse($pendingRevision->new_start_time)->format('g:i A') : '' }} – {{ $pendingRevision->new_end_time ? \Illuminate\Support\Carbon::parse($pendingRevision->new_end_time)->format('g:i A') : '' }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-slate-500">Facility</dt>
                    <dd class="mt-1 text-slate-900">{{ implode(', ', $pendingRevision->new_venue ?? []) }}</dd>
                </div>
                <div>
                    <dt class="font-medium text-slate-500">Reason from {{ $proposalAuthor?->role_label ?? 'the proposer' }}</dt>
                    <dd class="mt-1 text-slate-900">{{ $pendingRevision->revision_reason }}</dd>
                </div>
                @if($pendingRevision->response_deadline_at)
                    <div>
                        <dt class="font-medium text-slate-500">Respond by</dt>
                        <dd class="mt-1 text-slate-900">{{ $pendingRevision->response_deadline_at->format('M j, Y g:i A') }}</dd>
                    </div>
                @endif
            </dl>
            @if(! empty($pendingRevisionVenueChecks))
                {{-- REQ-08: each proposed venue is checked on its own; shown to the requestor and reviewers. --}}
                <div class="mt-3 rounded-2xl border border-amber-200 bg-white p-4" data-revision-venue-checks>
                    <p class="text-sm font-semibold text-slate-800">Availability of each proposed facility</p>
                    <ul class="mt-2 space-y-2">
                        @foreach($pendingRevisionVenueChecks as $venueCheck)
                            <li class="flex flex-wrap items-start justify-between gap-2 text-sm">
                                <span>
                                    <span class="font-medium text-slate-900">{{ $venueCheck['venue'] }}</span>
                                    @if($venueCheck['available'])
                                        <span class="ml-1 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800">Available</span>
                                    @else
                                        <span class="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Not available</span>
                                        <span class="mt-1 block text-xs text-red-800">{{ $venueCheck['message'] }}</span>
                                    @endif
                                </span>
                                @if((int) $currentUser->id === (int) $request->requested_by_id)
                                    <x-venue-calendar-button
                                        :venue="$venueCheck['venue']"
                                        :date="$pendingRevision->new_start_date?->toDateString()"
                                        :end-date="$pendingRevision->new_end_date?->toDateString()"
                                        :start-time="substr((string) $pendingRevision->new_start_time, 0, 5)"
                                        :end-time="substr((string) $pendingRevision->new_end_time, 0, 5)"
                                        :facility-request="$request"
                                        :use-provided-schedule="true"
                                        label="Check suggested schedule"
                                    />
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-slate-500">Checked now against current bookings. The facility custodian checks again before confirming.</p>
                </div>
            @endif
            @if($pendingRevision->memorandum_priority && (int) $currentUser->id === (int) $request->requested_by_id && ! $currentUser->isCustodian())
                <p class="mt-3 rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">This transfer is required by a memorandum. You are being informed of the destination and reason; requestor consent is not required.</p>
            @endif
            @if($currentUserMustRespond && !$requestorHasResponded && (int) $currentUser->id !== (int) $request->requested_by_id)
                <p class="mt-3 text-sm text-slate-600">The requestor must accept the suggested schedule before custodians can review it.</p>
            @endif
            @if($requestorHasResponded && $proposedVenuesForCustodian->isNotEmpty() && $currentRevisionResponse === 'pending')
                <div class="mt-4 rounded-xl border border-sky-200 bg-sky-50 p-3">
                    <p class="text-sm font-semibold text-sky-950">Review the suggested facility schedule</p>
                    <p class="mt-1 text-sm text-sky-900">Check the proposed date and time in the facility calendar. Availability will be checked again when you confirm.</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach($proposedVenuesForCustodian as $venueName)
                            <x-venue-calendar-button
                                :venue="$venueName"
                                :date="$pendingRevision->new_start_date?->toDateString()"
                                :end-date="$pendingRevision->new_end_date?->toDateString()"
                                :start-time="$pendingRevision->new_start_time"
                                :end-time="$pendingRevision->new_end_time"
                                :facility-request="$request"
                                :use-provided-schedule="true"
                                :availability-check-url="route('calendar.request-availability-check', $request)"
                                :availability-group="'revision-' . $pendingRevision->id . '-' . $currentUser->id"
                                label="Check suggested schedule"
                            />
                        @endforeach
                    </div>
                </div>
            @endif
            @if($currentUserCanRespond)
            @if($pendingRevision->conflict_detected && $pendingRevision->override_conflict)
                <p class="mt-3 rounded-xl border border-orange-200 bg-orange-50 p-3 text-sm text-orange-900">The suggested schedule has a resource conflict that the Supply Office chose to override. Please consider this before accepting.</p>
            @endif
            <div class="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <form method="POST" action="{{ route('request.revision.respond', [$request, $pendingRevision]) }}" data-swal-confirm data-swal-title="Decline this suggested schedule?" data-swal-text="Your existing reservation schedule will remain unchanged." data-swal-confirm-text="Yes, decline" data-swal-confirm-color="#dc2626">
                    @csrf
                    <input type="hidden" name="response" value="decline">
                    <button type="submit" class="w-full rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-100 sm:w-auto">{{ $currentUser->isCustodian() && (int) $currentUser->id !== (int) $request->requested_by_id ? 'Reject proposal' : 'Decline proposal' }}</button>
                </form>
                <form method="POST" action="{{ route('request.revision.respond', [$request, $pendingRevision]) }}" data-swal-confirm data-swal-title="Accept this suggested schedule?" data-swal-text="Your confirmation will be recorded. The booking changes only after all required responses." data-swal-confirm-text="Confirm schedule" data-swal-confirm-color="#059669">
                    @csrf
                    <input type="hidden" name="response" value="accept">
                    <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 sm:w-auto">{{ $currentUser->isCustodian() && (int) $currentUser->id !== (int) $request->requested_by_id ? 'Confirm as custodian' : 'Accept suggested schedule' }}</button>
                </form>
            </div>
            @else
                @if($currentRevisionResponse === 'accepted')
                    <p class="mt-3 text-sm text-slate-600">
                        Your confirmation has been recorded.
                        @if($pendingResponseCount > 0)
                            Waiting for {{ $pendingResponseCount }} required {{ \Illuminate\Support\Str::plural('response', $pendingResponseCount) }}:
                            {{ $pendingRevisionUsers->pluck('name')->implode(', ') }}.
                        @else
                            All required responses have been received.
                        @endif
                    </p>
                @else
                    <p class="mt-3 text-sm text-slate-600">
                        No response is required from you.
                        @if($pendingResponseCount > 0)
                            Waiting for {{ $pendingResponseCount }} required {{ \Illuminate\Support\Str::plural('response', $pendingResponseCount) }}:
                            {{ $pendingRevisionUsers->pluck('name')->implode(', ') }}.
                        @else
                            All required responses have been received.
                        @endif
                    </p>
                @endif
            @endif
        </section>
    @endif

    {{-- Role-Based Actions --}}
    <div style="display: grid; gap: 16px; margin-bottom: 24px !important;">
        @if(auth()->check() && auth()->user()->isRequestee() && auth()->id() === $request->requested_by_id && $hasCustodianApproval)
            <div class="bg-amber-50 border border-amber-200 rounded-3xl p-5 shadow-sm">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Request Change</h2>
                        <p class="text-sm text-slate-600">Part of this request is already approved. Submit a change request to edit it.</p>
                    </div>
                    @if($pendingChangeRequest)
                        <span class="shrink-0 rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">Change Waiting for Review</span>
                    @endif
                </div>
                @if($pendingChangeRequest)
                    <p class="mt-3 rounded-2xl border border-amber-200 bg-white/70 p-3 text-sm text-slate-700"><span class="font-semibold">Reason:</span> {{ $pendingChangeRequest->reason }}</p>
                @else
                    <form method="POST" action="{{ route('request.change.submit', $request->id) }}" class="mt-4 space-y-3">
                        @csrf
                        <label for="change-request-reason" class="block text-sm font-semibold text-slate-700">Why do you need to change this request?</label>
                        <textarea id="change-request-reason" name="reason" rows="3" minlength="10" maxlength="1000" required class="w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-700" placeholder="Example: I want to change the facility from Gymnasium to CHIC because CHIC is available on the selected date."></textarea>
                        <button type="submit" class="inline-flex items-center justify-center rounded-2xl bg-amber-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-700">Submit Change Request</button>
                    </form>
                @endif
            </div>
        @endif

        @if(auth()->check() && (auth()->user()->isCustodian() || auth()->user()->isAdmin()) && $pendingChangeRequest)
            <div class="bg-white border border-cyan-200 rounded-3xl p-5 shadow-sm">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Change Request Pending</h2>
                        <p class="text-sm text-slate-600">The requestor wants to change this request. Approving will open revision and reset the custodian review after the requestor saves changes.</p>
                        <p class="mt-3 rounded-2xl bg-slate-50 p-3 text-sm text-slate-700"><span class="font-semibold">Reason:</span> {{ $pendingChangeRequest->reason }}</p>
                    </div>
                </div>
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <form method="POST" action="{{ route('request.change.approve', $request->id) }}" data-swal-confirm data-swal-title="Allow this request change?" data-swal-text="The request will move to Needs Revision so the requestor can edit it." data-swal-confirm-text="Yes, allow change" data-swal-confirm-color="#059669">
                        @csrf
                        <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white">Allow Change</button>
                    </form>
                    <form method="POST" action="{{ route('request.change.reject', $request->id) }}" data-swal-confirm data-swal-title="Reject this change request?" data-swal-text="The existing request approvals will remain unchanged." data-swal-confirm-text="Yes, reject change" data-swal-confirm-color="#dc2626">
                        @csrf
                        <button type="submit" class="w-full rounded-2xl bg-red-600 px-5 py-3 text-sm font-semibold text-white">Reject Change</button>
                    </form>
                </div>
            </div>
        @endif

        @if(auth()->check() && auth()->user()->isRequestee() && auth()->id() === $request->requested_by_id && ($request->status === 'needs_reschedule' || $request->venue_status === 'needs_reschedule' || $request->equipment_status === 'needs_reschedule'))
            <div class="bg-amber-50 border border-amber-200 rounded-3xl p-5 shadow-sm">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Reschedule Needed</h2>
                        <p class="text-sm text-slate-600">Choose another facility, date or time. The request then returns to facility review.</p>
                    </div>
                    <a href="{{ route('requestor.edit', $request->id) }}" class="inline-flex items-center gap-2 rounded-2xl bg-amber-600 text-white px-5 py-3 text-sm font-semibold shadow-sm transition hover:bg-amber-700">
                        Reschedule Request
                    </a>
                </div>
            </div>
        @endif
        {{-- QA-7: a pending request nobody has reviewed yet can be edited in full. --}}
        @if(auth()->check() && auth()->user()->isRequestee() && auth()->id() === $request->requested_by_id && $request->status === 'pending' && $request->venue_status !== 'needs_reschedule' && $request->equipment_status !== 'needs_reschedule' && $request->isEditableByRequestor())
            <div class="flex flex-col gap-3 rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">Need to change something?</h2>
                    <p class="text-sm text-slate-600">You can edit this request until a custodian or the Supply Office starts reviewing it. Saving sends it back for review.</p>
                </div>
                <a href="{{ route('requestor.edit', $request->id) }}" class="inline-flex items-center justify-center rounded-2xl border border-slate-300 bg-white px-5 py-3 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50">Edit Request</a>
            </div>
        @endif

        @if(auth()->check() && auth()->user()->isRequestee() && auth()->id() === $request->requested_by_id && in_array($request->status, ['pending', 'approved'], true) && $request->start_date?->toDateString() > now()->toDateString())
            <div class="bg-white border border-emerald-200 rounded-3xl p-5 shadow-sm">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Requestor Actions</h2>
                        <p class="text-sm text-slate-500">
                            @if($request->status === 'approved')
                                Request cancellation by the previous calendar day. Supply Office confirmation is required, and the booking remains active until confirmed.
                            @else
                                Cancel this pending request before it advances through approval.
                            @endif
                        </p>
                    </div>
                    @if($request->cancellation_status === 'pending')
                        <span class="rounded-xl bg-amber-100 px-4 py-2 text-sm font-semibold text-amber-900">Cancellation awaiting Supply Office confirmation</span>
                    @else
                    <form method="POST" action="{{ route('request.cancel', $request->id) }}" class="flex-shrink-0" data-swal-confirm data-swal-title="{{ $request->status === 'approved' ? 'Request cancellation?' : 'Cancel this request?' }}" data-swal-text="{{ $request->status === 'approved' ? 'The Supply Office must confirm. Your approved reservation remains active until then.' : 'This action will cancel the pending request.' }}" data-swal-confirm-text="{{ $request->status === 'approved' ? 'Request cancellation' : 'Yes, cancel it' }}" data-swal-confirm-color="#dc2626">
                        @csrf
                        <button type="submit" class="inline-flex items-center gap-2 rounded-2xl bg-red-600 text-white px-5 py-3 text-sm font-semibold shadow-sm transition hover:bg-red-700">
                            {{ $request->status === 'approved' ? 'Request cancellation' : 'Cancel Request' }}
                        </button>
                    </form>
                    @endif
                </div>
            </div>
        @endif

        @if(\App\Services\CapacityExceptions::enabled() && auth()->check())
            @include('requestor.partials.capacity-exception')
        @endif

        @if(\App\Models\FacilityRequest::venueVerificationEnabled() && in_array($request->status, ['pending', 'approved'], true) && count($request->getVenueNames()) > 0)
            {{-- FIX-02: each venue's own custodian verification. --}}
            <section class="mb-6 rounded-3xl border border-slate-200 bg-white p-5 shadow-sm" data-venue-verifications>
                <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Facility verification</h2>
                <ul class="mt-2 divide-y divide-slate-100 text-sm">
                    @foreach($request->getVenueNames() as $verificationVenue)
                        @php
                            $verificationRecord = $request->venueConfirmation($verificationVenue);
                            $verificationCustodian = \App\Models\Venue::where('name', $verificationVenue)->first()?->custodian;
                        @endphp
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span class="font-medium text-slate-800">{{ $verificationVenue }}</span>
                            @if($verificationRecord)
                                <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">Confirmed by {{ $verificationRecord['by_name'] }} · {{ \Carbon\Carbon::parse($verificationRecord['at'])->timezone(config('app.timezone'))->format('M j, Y g:i A') }}</span>
                            @elseif($request->venue_status === 'approved')
                                <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">Confirmed</span>
                            @else
                                <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800">Waiting for {{ $verificationCustodian?->name ?? 'the facility custodian' }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if(auth()->check() && auth()->user()->isCustodian())
            @php
                $availabilityGroup = 'custodian-venue-' . $request->id;
                // Follow-up fixes: one card for the venue check (intro merged into it).
                $venueCheckCard = auth()->user()->isCustodianVenue() && $request->status !== 'cancelled' && ! $pendingRevision
                    && ! $hasEndorsed && ($canConfirmVenueAvailability || $canVenueCustodianReschedule);
            @endphp
            @if(auth()->user()->isCustodianVenue() && $request->status !== 'cancelled' && ! $venueCheckCard)
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-sky-100 bg-sky-50/70 px-4 py-3">
                    <div>
                        <p class="text-sm text-slate-600">Check each facility's schedule, then confirm it or suggest a new schedule.</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach($request->getVenueNames() as $venueName)
                                @if($assignedVenueNames->contains(mb_strtolower(trim($venueName))))
                                    @php
                                        $venueSchedule = $request->getVenueSchedule($venueName);
                                    @endphp
                                    <x-venue-calendar-button
                                        :venue="$venueName"
                                        :date="$venueSchedule['start_date'] ?? now()->toDateString()"
                                        :end-date="$venueSchedule['end_date'] ?? now()->toDateString()"
                                        :start-time="$venueSchedule['start_time'] ?? null"
                                        :end-time="$venueSchedule['end_time'] ?? null"
                                        :facility-request="$request"
                                        :availability-check-url="route('calendar.request-availability-check', $request)"
                                        :availability-group="$availabilityGroup"
                                        label="Check facility calendar"
                                    />
                                @endif
                            @endforeach
                        </div>
                        <p data-availability-summary="{{ $availabilityGroup }}" class="mt-2 hidden text-xs font-medium text-slate-600" aria-live="polite"></p>
                    </div>
                </div>
            @endif
            @if($request->status === 'cancelled')
                <div class="bg-white border border-slate-200 rounded-3xl p-5 shadow-sm">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-900">Custodian Verification</h2>
                            <p class="text-sm text-slate-500">This request was cancelled by the requester and no custodial action is required.</p>
                        </div>
                        <span class="px-3 py-1 rounded-full text-xs font-semibold bg-slate-100 text-slate-700">
                            Cancelled
                        </span>
                    </div>
                </div>
            @elseif($pendingRevision)
                <div class="rounded-3xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">
                    <h2 class="font-semibold">Suggested schedule awaiting confirmation</h2>
                    <p class="mt-1">
                        @if(in_array(($pendingRevisionResponses[(string) $request->requested_by_id] ?? 'pending'), ['accepted', 'not_required'], true))
                            The requestor has responded. The assigned facility custodian must confirm the suggested schedule before the request can continue.
                        @else
                            Facility availability review will begin after the requestor responds to the suggested schedule.
                        @endif
                    </p>
                </div>
            @elseif(!$hasEndorsed && ($canConfirmVenueAvailability || $canApproveAssignedEquipment || $canVenueCustodianReschedule))
                <div class="bg-white border border-slate-200 rounded-3xl p-5 shadow-sm">
                    <div class="flex flex-col gap-4">
                        <div class="flex items-center justify-between gap-4">
                            <div>
                                <h2 class="text-lg font-semibold text-slate-900">{{ $canConfirmVenueAvailability || $canVenueCustodianReschedule ? ($request->venue_status === 'needs_reschedule' ? 'Facility Schedule Update' : 'Check Facility Schedule') : 'Equipment Review' }}</h2>
                                <p class="text-sm text-slate-500">{{ $canConfirmVenueAvailability || $canVenueCustodianReschedule ? ($request->venue_status === 'needs_reschedule' ? 'The requested schedule is unavailable. Suggest a new date and time for the requester and affected custodians to review.' : 'Check the facility calendar, then confirm whether the requested schedule is available. The Supply Office will review it next. This does not approve the request.') : 'Endorse your assigned equipment if it is available and ready, or decline it with a reason. This does not approve or reject the reservation.' }}</p>
                            </div>
                            <span class="px-3 py-1 rounded-full text-xs font-semibold bg-yellow-100 text-yellow-700">
                                Your Review Is Needed
                            </span>
                        </div>
                        @if($venueCheckCard ?? false)
                            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4" data-venue-check-card>
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Requested facility and schedule</p>
                                <ul class="mt-2 space-y-1 text-sm text-slate-800">
                                    @foreach($request->getVenueScheduleSummaries() as $summary)
                                        @if($assignedVenueNames->contains(mb_strtolower(trim($summary['venue']))))
                                            <li><span class="font-semibold">{{ $summary['venue'] }}</span> · {{ $summary['label'] }} · {{ $request->participantsForVenue($summary['venue']) }} participants</li>
                                        @endif
                                    @endforeach
                                </ul>
                                <p class="mt-1 text-xs text-slate-600" data-venue-check-requestor>Requestor: {{ $request->requester?->name ?? $request->requested_by ?? '—' }}</p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    @foreach($request->getVenueNames() as $venueName)
                                        @if($assignedVenueNames->contains(mb_strtolower(trim($venueName))))
                                            @php $venueSchedule = $request->getVenueSchedule($venueName); @endphp
                                            <x-venue-calendar-button
                                                :venue="$venueName"
                                                :date="$venueSchedule['start_date'] ?? now()->toDateString()"
                                                :end-date="$venueSchedule['end_date'] ?? now()->toDateString()"
                                                :start-time="$venueSchedule['start_time'] ?? null"
                                                :end-time="$venueSchedule['end_time'] ?? null"
                                                :facility-request="$request"
                                                :availability-check-url="route('calendar.request-availability-check', $request)"
                                                :availability-group="$availabilityGroup"
                                                label="Check facility calendar"
                                            />
                                        @endif
                                    @endforeach
                                </div>
                                <p data-availability-summary="{{ $availabilityGroup }}" class="mt-2 hidden text-xs font-medium text-slate-600" aria-live="polite"></p>
                            </div>
                        @endif

                        <div class="flex flex-col gap-3 sm:flex-row">
                            @if($canConfirmVenueAvailability || $canApproveAssignedEquipment)
                                <form method="POST" action="{{ route('request.custodian.verify', $request->id) }}" data-availability-actions="{{ $canConfirmVenueAvailability ? $availabilityGroup : '' }}" data-availability-confirm="{{ $canConfirmVenueAvailability ? $availabilityGroup : '' }}" class="{{ $canConfirmVenueAvailability ? 'hidden ' : '' }}sm:flex-1" data-swal-confirm data-swal-title="{{ $canConfirmVenueAvailability ? 'Confirm the facility is available?' : 'Endorse this equipment?' }}" data-swal-text="{{ $canConfirmVenueAvailability ? 'The Supply Office will review the request next. It is not approved yet.' : 'You confirm the equipment is available, working and ready. Final approval still rests with the Supply Office.' }}" data-swal-confirm-text="{{ $canConfirmVenueAvailability ? 'Confirm availability' : 'Endorse equipment' }}" data-swal-confirm-color="#059669">
                                    @csrf
                                    <button type="submit" class="w-full inline-flex items-center justify-center rounded-2xl bg-emerald-600 text-white px-5 py-3 text-sm font-semibold shadow-sm transition hover:bg-emerald-700">
                                        {{ $canConfirmVenueAvailability ? 'Confirm facility is available' : 'Endorse Equipment' }}
                                    </button>
                                </form>
                            @endif
                            @if($canApproveAssignedEquipment)
                                <button type="button" data-toggle-equipment-decline aria-expanded="{{ $errors->has('decline_reason') || $errors->has('notes') ? 'true' : 'false' }}" aria-controls="equipment-decline-form" class="w-full sm:flex-1 inline-flex items-center justify-center rounded-2xl border border-red-200 bg-white px-5 py-3 text-sm font-semibold text-red-700 shadow-sm transition hover:bg-red-50">
                                    Decline Equipment
                                </button>
                            @endif
                            @if($canVenueCustodianReschedule)
                                <button type="button" id="open-venue-reschedule-form" data-availability-conflict-action="{{ $canConfirmVenueAvailability ? $availabilityGroup : '' }}" class="{{ $canConfirmVenueAvailability ? 'hidden ' : '' }}w-full sm:flex-1 inline-flex items-center justify-center rounded-2xl border border-amber-300 bg-amber-50 px-5 py-3 text-sm font-semibold text-amber-800 shadow-sm transition hover:bg-amber-100">
                                    Suggest a new schedule
                                </button>
                            @endif
                        </div>

                        @if($canApproveAssignedEquipment)
                            <form id="equipment-decline-form" method="POST" action="{{ route('request.custodian.reject', $request->id) }}" class="{{ $errors->has('decline_reason') || $errors->has('notes') ? '' : 'hidden ' }}rounded-2xl border border-red-200 bg-red-50/50 p-4 space-y-3" data-swal-confirm data-swal-title="Decline this equipment?" data-swal-text="Only your equipment is declined. The reservation is not rejected; the Supply Office decides next." data-swal-confirm-text="Decline equipment" data-swal-confirm-color="#dc2626">
                                @csrf
                                <div>
                                    <h3 class="font-semibold text-red-900">Decline equipment</h3>
                                    <p class="mt-0.5 text-xs text-red-800">This affects only your assigned equipment, not the reservation.</p>
                                </div>
                                <label class="block text-sm font-medium text-slate-700">Reason <span class="text-red-600" aria-hidden="true">*</span>
                                    <select name="decline_reason" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                                        <option value="">Choose a reason</option>
                                        @foreach(\App\Support\EquipmentCustodianDecision::DECLINE_REASONS as $reasonKey => $reasonLabel)
                                            <option value="{{ $reasonKey }}" @selected(old('decline_reason') === $reasonKey)>{{ $reasonLabel }}</option>
                                        @endforeach
                                    </select>
                                    @error('decline_reason')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                                </label>
                                {{-- FIX-01: which of your items, and how many, cannot be provided. --}}
                                <fieldset class="rounded-xl border border-red-100 bg-white p-3">
                                    <legend class="px-1 text-sm font-medium text-slate-700">Unavailable equipment and quantity</legend>
                                    <div class="space-y-2">
                                        @foreach($request->getAssignedEquipmentForCustodian((int) auth()->user()->id) as $declineItem => $declineQty)
                                            <label class="flex items-center justify-between gap-3 text-sm text-slate-700">
                                                <span>{{ $declineItem }} <span class="text-xs text-slate-500">({{ $declineQty }} requested)</span></span>
                                                <input type="number" name="unavailable[{{ $declineItem }}]" min="0" max="{{ $declineQty }}" value="{{ old('unavailable.' . $declineItem, $declineQty) }}" class="w-24 rounded-lg border border-slate-300 px-2 py-1 text-sm">
                                            </label>
                                        @endforeach
                                    </div>
                                    <p class="mt-1 text-xs text-slate-500">Enter 0 for items you can provide in full.</p>
                                    @error('unavailable')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                                </fieldset>
                                <label class="block text-sm font-medium text-slate-700">Remarks <span class="font-normal text-slate-500">(required for "another operational reason")</span>
                                    <textarea name="notes" rows="2" maxlength="1000" class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm" placeholder="Add details, e.g. which unit is affected">{{ old('notes') }}</textarea>
                                    @error('notes')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                                </label>
                                <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                                    <button type="button" data-toggle-equipment-decline class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Cancel</button>
                                    <button type="submit" class="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">Decline Equipment</button>
                                </div>
                            </form>
                            <script>
                                document.querySelectorAll('[data-toggle-equipment-decline]').forEach((button) => {
                                    button.addEventListener('click', () => {
                                        const form = document.getElementById('equipment-decline-form');
                                        const open = form.classList.toggle('hidden') === false;
                                        document.querySelectorAll('[aria-controls="equipment-decline-form"]').forEach((b) => b.setAttribute('aria-expanded', open ? 'true' : 'false'));
                                        if (open) form.querySelector('select')?.focus();
                                    });
                                });
                            </script>
                        @endif

                        @if($canVenueCustodianReschedule && $canConfirmVenueAvailability)
                            <button type="button" data-availability-confirm="{{ $availabilityGroup }}" data-suggest-instead class="hidden self-start text-xs font-semibold text-amber-800 underline">Suggest a different schedule instead</button>
                            <script>
                                document.querySelector('[data-suggest-instead]')?.addEventListener('click', () => {
                                    document.getElementById('open-venue-reschedule-form')?.click();
                                });
                            </script>
                        @endif

                        @if($canVenueCustodianReschedule)
                            <form id="venue-reschedule-form" method="POST" action="{{ route('custodian.requests.revise') }}" class="hidden rounded-2xl border border-amber-200 bg-amber-50/60 p-4 space-y-4">
                                @csrf
                                <input type="hidden" name="facility_request_id" value="{{ $request->id }}">
                                <fieldset>
                                    <legend class="text-sm font-medium text-slate-700">Proposed facility(s)</legend>
                                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                        @foreach($revisionVenueOptions as $venueOption)
                                            <label class="flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                                                <input type="checkbox" name="venue[]" value="{{ $venueOption }}" data-revision-venue class="rounded border-slate-300 text-amber-600" @checked($request->booksVenue($venueOption))>
                                                <span>{{ $venueOption }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @php $unavailableRequestedVenues = collect($request->getVenueNames())->filter(fn ($name) => \App\Models\FacilityRequest::matchVenueOption($name, $revisionVenueOptions) === null); @endphp
                                    @if($unavailableRequestedVenues->isNotEmpty())
                                        <span class="mt-1 block text-xs text-amber-700">Requested but no longer bookable: {{ $unavailableRequestedVenues->implode(', ') }}. Choose another facility.</span>
                                    @endif
                                    <span class="mt-1 block text-xs text-slate-500">Any active facility can be proposed. A facility assigned to another custodian must also be confirmed by that custodian.</span>
                                </fieldset>
                                @foreach($request->getEquipmentItems() as $equipmentItem)
                                    <input type="hidden" name="equipment[]" value="{{ $equipmentItem }}">
                                    <input type="hidden" name="equipment_quantities[{{ $equipmentItem }}]" value="{{ $request->getEquipmentQuantities()[$equipmentItem] ?? 1 }}">
                                @endforeach
                                <div>
                                    <h3 class="font-semibold text-amber-950">Propose another schedule</h3>
                                    <p class="mt-1 text-sm text-amber-900">Change the date, time or facility. The facility custodian checks availability again before confirming.</p>
                                </div>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <label class="text-sm font-medium text-slate-700">New start date
                                        <input type="date" name="start_date" min="{{ now()->toDateString() }}" value="{{ $request->start_date?->toDateString() }}" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                    </label>
                                    <label class="text-sm font-medium text-slate-700">New end date
                                        <input type="date" name="end_date" min="{{ now()->toDateString() }}" value="{{ ($request->end_date ?? $request->start_date)?->toDateString() }}" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                    </label>
                                    <label class="text-sm font-medium text-slate-700">New start time
                                        <input type="time" name="start_time" value="{{ $request->start_time ? substr((string) $request->start_time, 0, 5) : '' }}" step="60" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                    </label>
                                    <label class="text-sm font-medium text-slate-700">New end time
                                        <input type="time" name="end_time" value="{{ $request->end_time ? substr((string) $request->end_time, 0, 5) : '' }}" step="60" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                    </label>
                                    <p class="sm:col-span-2 text-xs text-slate-500">Pick the time from the time picker (hours and minutes). Reservations must start and end after 5:00 AM.</p>
                                </div>
                                <div class="rounded-xl border border-sky-200 bg-white p-3" data-revision-calendar data-calendar-embed-url="{{ route('calendar.embed') }}" data-request-id="{{ $request->id }}">
                                    <p class="text-sm font-semibold text-sky-900">Check facility calendar</p>
                                    <p class="mt-0.5 text-xs text-slate-500">Opens the calendar for each ticked facility with the dates and times above.</p>
                                    <div class="mt-2 flex flex-wrap gap-2" data-revision-calendar-buttons></div>
                                </div>
                                <label class="block text-sm font-medium text-slate-700">Reason for rescheduling
                                    <textarea name="revision_reason" minlength="10" maxlength="1000" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2" placeholder="Explain why this facility schedule needs to change."></textarea>
                                </label>
                                <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                                    <button type="button" id="cancel-venue-reschedule-form" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Cancel</button>
                                    <button type="submit" class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Send Suggested Schedule</button>
                                </div>
                                <p id="venue-reschedule-feedback" class="hidden rounded-xl px-3 py-2 text-sm" role="status" aria-live="polite"></p>
                            </form>
                        @endif

                        <div class="grid gap-3 sm:grid-cols-2">
                            @if(auth()->user()->isCustodianVenue())
                                <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4">
                                    <p class="text-sm font-semibold text-slate-700">Requested Facility(s)</p>
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        @forelse($request->getVenueNames() as $venue)
                                            <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-700 text-xs">{{ $venue }}</span>
                                        @empty
                                            <p class="text-xs text-slate-500">No facility requested.</p>
                                        @endforelse
                                    </div>
                                </div>
                            @endif

                            @if(auth()->user()->isCustodianEquipment() && !empty($currentCustodianEquipment))
                                <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4">
                                    <p class="text-sm font-semibold text-slate-700">Assigned Equipment</p>
                                    <div class="mt-3 space-y-2">
                                        @foreach($currentCustodianEquipment as $itemName => $qty)
                                            <div class="flex items-center justify-between rounded-xl bg-white border border-slate-200 px-3 py-2">
                                                <span class="text-sm text-slate-700">{{ $itemName }}</span>
                                                <span class="text-xs font-semibold text-slate-600">Qty {{ $qty }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @else
                <div class="bg-white border border-slate-200 rounded-3xl p-5 shadow-sm">
                    <div class="flex flex-col gap-4">
                        <div class="flex items-center justify-between gap-4">
                            <div>
                                <h2 class="text-lg font-semibold text-slate-900">Custodian Verification</h2>
                                <p class="text-sm text-slate-500">
                                    @if(auth()->user()->isCustodianEquipment() && $request->supply_office_review_status !== 'confirmed' && $request->status === 'pending')
                                        Waiting for facility availability confirmation and Supply Office confirmation. Equipment approval is not open yet.
                                    @else
                                        @php
                                            $myDecision = $request->histories()->where('user_id', auth()->user()->id)
                                                ->whereIn('action', ['custodian_endorsed', 'venue_availability_unavailable', 'equipment_declined'])->latest('occurred_at')->first();
                                            $mySuggestion = auth()->user()->isCustodianVenue()
                                                ? $request->revisionHistories()->where('revised_by_id', auth()->user()->id)->latest()->first()
                                                : null;
                                        @endphp
                                        @if($mySuggestion && (! $myDecision || $mySuggestion->created_at->greaterThan(\Carbon\Carbon::parse($myDecision->occurred_at))))
                                            New schedule suggested by {{ auth()->user()->name }} on {{ $mySuggestion->created_at->format('M j, Y g:i A') }}.
                                        @elseif($myDecision)
                                            {{ $myDecision->action === 'custodian_endorsed' ? (auth()->user()->isCustodianVenue() ? 'Schedule confirmed' : 'Equipment endorsed') : 'Decision recorded' }} by {{ auth()->user()->name }} on {{ \Carbon\Carbon::parse($myDecision->occurred_at)->format('M j, Y g:i A') }}.
                                        @else
                                            Your custody decision has already been recorded.
                                        @endif
                                    @endif
                                </p>
                            </div>
                            <span class="px-3 py-1 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-700">
                                {{ auth()->user()->isCustodianEquipment() && $request->supply_office_review_status !== 'confirmed' && $request->status === 'pending' ? 'Waiting for earlier steps' : 'Step Complete' }}
                            </span>
                        </div>

                        <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4">
                            <p class="text-sm font-semibold text-slate-700">Your endorsement status</p>
                            <p class="mt-2 text-sm text-slate-700">
                                @if(auth()->user()->isCustodianEquipment() && $request->supply_office_review_status !== 'confirmed' && $request->status === 'pending')
                                    Facility availability → Supply Office confirmation → Your equipment review
                                @else
                                    Completed
                                @endif
                            </p>
                        </div>
                    </div>
                </div>
            @endif
            @php
                $issueReportItems = auth()->user()->isCustodianEquipment() && in_array($request->status, ['pending', 'approved'], true)
                    ? array_keys($request->getAssignedEquipmentForCustodian((int) auth()->user()->id))
                    : [];
                $hasIssueErrors = $errors->has('issue_item') || $errors->has('issue_type') || $errors->has('issue_remarks');
            @endphp
            @if($issueReportItems !== [])
                <details class="group bg-white border border-slate-200 rounded-3xl p-5 shadow-sm" @if($hasIssueErrors) open @endif>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3">
                        <span>
                            <span class="block text-base font-semibold text-slate-900">Report Equipment Issue</span>
                            <span class="block text-sm text-slate-500">Damage, maintenance, missing parts or safety concerns. The reservation is not changed.</span>
                        </span>
                        <span class="shrink-0 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800 group-open:hidden">Report</span>
                    </summary>
                    <form method="POST" action="{{ route('request.custodian.equipment-issue', $request->id) }}" class="mt-4 grid gap-3 sm:grid-cols-2" data-swal-confirm data-swal-title="Send this issue report?" data-swal-text="The Supply Office will be notified. The reservation is not changed." data-swal-confirm-text="Send report" data-swal-confirm-color="#d97706">
                        @csrf
                        <label class="text-sm font-medium text-slate-700">Equipment
                            <select name="issue_item" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                                @if(count($issueReportItems) > 1)<option value="">Choose equipment</option>@endif
                                @foreach($issueReportItems as $issueItem)
                                    <option value="{{ $issueItem }}" @selected(old('issue_item') === (string) $issueItem)>{{ $issueItem }}</option>
                                @endforeach
                            </select>
                            @error('issue_item')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                        </label>
                        <label class="text-sm font-medium text-slate-700">Issue
                            <select name="issue_type" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                                <option value="">Choose the issue</option>
                                @foreach(\App\Support\EquipmentCustodianDecision::ISSUE_TYPES as $issueKey => $issueLabel)
                                    <option value="{{ $issueKey }}" @selected(old('issue_type') === $issueKey)>{{ $issueLabel }}</option>
                                @endforeach
                            </select>
                            @error('issue_type')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                        </label>
                        <label class="sm:col-span-2 text-sm font-medium text-slate-700">Details
                            <textarea name="issue_remarks" rows="2" required minlength="5" maxlength="1000" class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm" placeholder="Describe the problem">{{ old('issue_remarks') }}</textarea>
                            @error('issue_remarks')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                        </label>
                        <div class="sm:col-span-2 flex justify-end">
                            <button type="submit" class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Send Report</button>
                        </div>
                    </form>
                </details>
            @endif
        @endif

        @if(auth()->check() && auth()->user()->isAdmin())
            <div class="bg-white border border-slate-200 rounded-3xl p-5 shadow-sm">
                <div class="flex flex-col gap-4">
                    <div>
                        @if($adminVenuePending)
                            <h2 class="text-lg font-semibold text-slate-900">Facility Schedule Check</h2>
                            <p class="text-sm text-slate-500">Waiting for the assigned Facility Custodian to confirm availability.</p>
                        @elseif($adminSupplyPending)
                            <h2 class="text-lg font-semibold text-slate-900">Supply Office Review</h2>
                            <p class="text-sm text-slate-500">The facility is confirmed. Supply Office staff must check for schedule conflicts, then confirm or mark it unavailable.</p>
                        @elseif($adminEquipmentPending)
                            <h2 class="text-lg font-semibold text-slate-900">Equipment Review</h2>
                            <p class="text-sm text-slate-500">Waiting for assigned equipment custodians: {{ $pendingCustodianNames ?: 'No pending custodian listed' }}.</p>
                        @elseif($adminFinalReady && auth()->user()->isFinalApprover())
                            <h2 class="text-lg font-semibold text-slate-900">Final Approval</h2>
                            <p class="text-sm text-slate-500">All required facility, Supply Office, and equipment stages are complete.</p>
                        @elseif($adminFinalReady)
                            <h2 class="text-lg font-semibold text-slate-900">Awaiting Final Approval</h2>
                            <p class="text-sm text-slate-500">Supply Office review is complete. The designated final approver will decide.</p>
                        @elseif($request->status === 'approved')
                            <h2 class="text-lg font-semibold text-slate-900">Reservation Approved</h2>
                            <p class="text-sm text-emerald-600 font-medium">✓ Request has been approved and finalized.</p>
                        @elseif($request->status === 'rejected')
                            <h2 class="text-lg font-semibold text-slate-900">Reservation Declined</h2>
                            <p class="text-sm text-red-600 font-medium">✗ This request has been declined.</p>
                        @else
                            <h2 class="text-lg font-semibold text-slate-900">Workflow Review</h2>
                            <p class="text-sm text-slate-500">Actions are unavailable until the current workflow stage is complete.</p>
                        @endif
                    </div>

                    @if($venueConfirmationHistory)
                        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4">
                            <p class="whitespace-pre-line text-sm font-semibold text-emerald-900">{{ $venueConfirmationHistory->detail }}</p>
                        </div>
                    @endif
                    @if($supplyConfirmationHistory)
                        <div class="rounded-2xl border border-cyan-200 bg-cyan-50 p-4">
                            <p class="whitespace-pre-line text-sm font-semibold text-cyan-900">{{ str_replace('\\n', "\n", $supplyConfirmationHistory->detail) }}</p>
                        </div>
                    @endif

                    @if(in_array($request->status, ['pending', 'approved'], true))
                        @if($request->status === 'approved')
                            <div class="rounded-2xl bg-emerald-50 border border-emerald-200 p-4 mb-4">
                                <p class="text-sm font-semibold text-emerald-900">Approval Complete</p>
                                <p class="text-xs text-emerald-700">Only the Supply Office can propose changes to this approved reservation.</p>
                            </div>
                        @endif
                        <div class="grid gap-3 sm:grid-cols-2">
                            @if($adminSupplyPending)
                                @foreach($venueScheduleSummaries as $schedule)
                                    <x-venue-calendar-button
                                        :venue="$schedule['venue']"
                                        :date="$schedule['start_date'] ?? now()->toDateString()"
                                        :end-date="$schedule['end_date'] ?? ($schedule['start_date'] ?? now()->toDateString())"
                                        :start-time="$schedule['start_time'] ?? null"
                                        :end-time="$schedule['end_time'] ?? null"
                                        :facility-request="$request"
                                        :availability-check-url="route('calendar.request-availability-check', $request)"
                                        :availability-group="'admin-supply-availability-' . $request->id"
                                        label="Check calendar"
                                    />
                                @endforeach
                                {{-- Unified workflow: Confirm / Suggest appear only after the calendar check. --}}
                                <p data-availability-summary="admin-supply-availability-{{ $request->id }}" class="sm:col-span-2 hidden text-xs font-medium text-slate-600" aria-live="polite"></p>
                                @if($approvalCutoffReason)
                                <p class="sm:col-span-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">Availability can no longer be confirmed. {{ $approvalCutoffReason }}</p>
                                @else
                                <button type="button" data-availability-conflict-action="admin-supply-availability-{{ $request->id }}" data-open-supply-suggestion class="sm:col-span-2 hidden w-full items-center justify-center rounded-2xl bg-amber-600 px-5 py-3 text-sm font-semibold text-white hover:bg-amber-700">
                                    Suggest a New Schedule
                                </button>
                                <form method="POST" action="{{ route('supply-office.requests.availability-review') }}" data-availability-confirm="admin-supply-availability-{{ $request->id }}" data-swal-confirm data-swal-title="Confirm facility availability?" data-swal-loading-text="Confirming availability..." class="hidden sm:col-span-2">
                                    @csrf
                                    <input type="hidden" name="id" value="{{ $request->id }}">
                                    <input type="hidden" name="decision" value="available">
                                    @if($request->isOutsiderInquiry())
                                        <div class="mb-3 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950">
                                            <p class="font-semibold">Outsider inquiry: availability verification only</p>
                                            <p class="mt-1 text-xs">Final Approval by the PIT Supply Office Admin follows, subject to requirements. IGP then coordinates the Request Letter requirements and any schedule hold.</p>
                                        </div>
                                    @endif
                                    @if($request->is_emergency)
                                        <label class="mb-3 flex items-center gap-2 text-sm font-medium text-amber-800">
                                            <input type="checkbox" name="urgent_document_validated" value="1" required class="rounded border-amber-400">
                                            Urgent memo/proposal reviewed
                                        </label>
                                        @if($urgentApprovedOverlaps->isNotEmpty())
                                            <div class="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                                <p class="font-semibold">Overlaps approved reservation(s): {{ $urgentApprovedOverlaps->pluck('control_number')->implode(', ') }}</p>
                                                <p class="mt-1 text-xs">Urgency does not decide the facility. Continue only if this activity is better suited to the facility; you will then resolve the other reservation (alternative facility, new schedule or decline). Otherwise suggest a new schedule for this urgent request.</p>
                                                <label class="mt-2 flex items-center gap-2 font-medium">
                                                    <input type="checkbox" name="urgent_conflict_reviewed" value="1" class="rounded border-amber-400">
                                                    I reviewed the overlap and want to continue
                                                </label>
                                            </div>
                                        @endif
                                    @endif
                                    @if($request->venuesWithoutCapacity() !== [])
                                        <p class="mb-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">
                                            Capacity not set for: {{ implode(', ', $request->venuesWithoutCapacity()) }}. Check that it fits {{ $request->expected_participants }} participants before confirming.
                                        </p>
                                    @endif
                                    @if($request->capacityExceptionVenues() !== [])
                                        {{-- Part 2: decided by the venue custodian; the Supply Office cannot approve it. --}}
                                        <p class="mb-3 rounded-xl border {{ $request->capacityExceptionResolved() ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900' }} p-3 text-sm" data-capacity-status>
                                            Capacity exception ({{ implode(', ', array_keys($request->capacityExceptionVenues())) }}):
                                            {{ $request->capacityExceptionResolved() ? 'approved by the facility custodian.' : 'waiting for the facility custodian. Availability cannot be confirmed until it is approved.' }}
                                        </p>
                                    @endif
                                    <button type="submit" class="w-full inline-flex items-center justify-center rounded-2xl bg-emerald-600 text-white px-5 py-3 text-sm font-semibold hover:bg-emerald-700">
                                        Confirm Availability
                                    </button>
                                </form>
                                @endif
                            @elseif($adminVenuePending)
                                <div class="sm:col-span-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">No Supply Office action is available before the Facility Custodian confirms.</div>
                            @elseif($adminEquipmentPending)
                                <div class="sm:col-span-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">
                                    @if($request->equipment_status === 'rejected')
                                        Equipment was declined by its custodian{{ $request->equipment_notes ? ': ' . $request->equipment_notes : '.' }}
                                        <span class="mt-1 block font-normal">The request is still pending. Suggest a new schedule or request a revision.</span>
                                    @else
                                    Final approval is disabled until every assigned equipment custodian approves.
                                    @endif
                                    @if ($request->getEquipmentItemsWithoutCustodian() !== [])
                                        <span class="mt-1 block">No custodian is assigned to: {{ implode(', ', $request->getEquipmentItemsWithoutCustodian()) }}. Assign one in Equipment management so it can be reviewed.</span>
                                    @endif
                                </div>
                            @elseif($adminOutsiderBlocker)
                                <div class="sm:col-span-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">{{ $adminOutsiderBlocker }}</div>
                            @elseif($adminAwaitingVerification)
                                <div class="sm:col-span-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">
                                    Final approval is disabled until the requester's ID is verified.
                                    <a href="{{ route('supply-office.verifications') }}" class="font-semibold underline">Open Account Verification</a>
                                </div>
                            @elseif($adminFinalReady && auth()->user()->isFinalApprover() && ($supplyDecisions['approve_blocked'] ?? false))
                                <div class="sm:col-span-2 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-900" data-approve-blocked>
                                    Approval is not available: this request overlaps approved reservation {{ $supplyDecisions['pending_conflicts']->pluck('control_number')->implode(', ') }}. Suggest a new schedule or assign another facility.
                                </div>
                            @elseif($adminFinalReady && auth()->user()->isFinalApprover())
                                @if($approvalCutoffReason)
                                <p class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">Final approval is closed. {{ $approvalCutoffReason }}</p>
                                @else
                                <form method="POST" action="{{ route('request.supply.final-approval', $request->id) }}" class="approval-form">
                                    @csrf
                                    @if($urgentApprovedOverlaps->isNotEmpty())
                                        <p class="mb-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">Overlaps approved reservation(s) {{ $urgentApprovedOverlaps->pluck('control_number')->implode(', ') }}. Approving opens a conflict you resolve next; nothing changes for them automatically.</p>
                                    @endif
                                    <button type="button" onclick="handleFinalApproval(event)"
                                            class="w-full inline-flex items-center justify-center rounded-2xl bg-emerald-600 text-white px-5 py-3 text-sm font-semibold shadow-sm transition hover:bg-emerald-700">
                                        {{ $request->awaitingOutsiderFinalApproval() ? 'Grant Final Approval (Subject to Requirements)' : 'Approve Reservation' }}
                                    </button>
                                </form>
                                @endif
                            @elseif($adminFinalReady)
                                <div class="sm:col-span-2 rounded-2xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm font-medium text-sky-800">
                                    All reviews are complete. Final approval is restricted to the designated approver.
                                </div>
                            @endif
                            {{-- CHG-01: only when there is a conflict, an urgent request needs the slot, or the requestor asked. --}}
                            {{-- Follow-up fixes: rescheduling is offered only for an actual conflict (see the decisions panel). --}}
                            @if(false && ($scheduleChangeReason ?? null))
                                <p class="sm:col-span-2 lg:col-span-3 text-xs font-medium text-amber-800">Schedule change available: {{ $scheduleChangeReason }}</p>
                                <button type="button" id="open-reschedule-form" class="sm:col-span-2 lg:col-span-1 w-full inline-flex items-center justify-center rounded-2xl border border-amber-200 bg-amber-50 text-amber-700 px-5 py-3 text-sm font-semibold shadow-sm transition hover:bg-amber-100">
                                    Reschedule
                                </button>
                            @endif
                        </div>
                        @if($supplyDecisions)
                            <div class="mt-3">@include('requestor.partials.supply-decisions', ['supplyDecisions' => $supplyDecisions])</div>
                        @endif

                        <form id="reschedule-form" method="POST" action="{{ route('supply-office.requests.revise') }}" data-request-control-number="{{ $request->control_number }}" class="hidden rounded-2xl border border-amber-200 bg-amber-50/60 p-4 space-y-4">
                            @csrf
                            <div>
                                <h3 class="font-semibold text-amber-950">Suggest a new schedule</h3>
                                <p class="mt-1 text-sm text-amber-900">The existing booking remains active until all affected custodians and users confirm. Proposals expire after 24 hours if unanswered.</p>
                            </div>
                            <input type="hidden" name="facility_request_id" value="{{ $request->id }}">
                            <fieldset>
                                    <legend class="text-sm font-medium text-slate-700">Proposed facility(s)</legend>
                                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                        @foreach($revisionVenueOptions as $venueOption)
                                            <label class="flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                                                <input type="checkbox" name="venue[]" value="{{ $venueOption }}" data-revision-venue class="rounded border-slate-300 text-amber-600" @checked($request->booksVenue($venueOption))>
                                                <span>{{ $venueOption }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @php $unavailableRequestedVenues = collect($request->getVenueNames())->filter(fn ($name) => \App\Models\FacilityRequest::matchVenueOption($name, $revisionVenueOptions) === null); @endphp
                                    @if($unavailableRequestedVenues->isNotEmpty())
                                        <span class="mt-1 block text-xs text-amber-700">Requested but no longer bookable: {{ $unavailableRequestedVenues->implode(', ') }}. Choose another facility.</span>
                                    @endif
                                    <span class="mt-1 block text-xs text-slate-500">Select every facility that should be part of the new schedule. Each facility is checked on its own.</span>
                                </fieldset>
                            @foreach($equipmentItems as $equipmentItem)
                                <input type="hidden" name="equipment[]" value="{{ $equipmentItem }}">
                                <input type="hidden" name="equipment_quantities[{{ $equipmentItem }}]" value="{{ $equipmentQuantities[$equipmentItem] ?? 1 }}">
                            @endforeach
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium text-slate-700">New start date
                                    <input type="date" name="start_date" value="{{ $request->start_date?->format('Y-m-d') }}" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <label class="text-sm font-medium text-slate-700">New end date
                                    <input type="date" name="end_date" value="{{ ($request->end_date ?? $request->start_date)?->format('Y-m-d') }}" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <label class="text-sm font-medium text-slate-700">New start time
                                    <input type="time" name="start_time" value="{{ $request->start_time ? substr((string) $request->start_time, 0, 5) : '' }}" step="60" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <label class="text-sm font-medium text-slate-700">New end time
                                    <input type="time" name="end_time" value="{{ $request->end_time ? substr((string) $request->end_time, 0, 5) : '' }}" step="60" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                                </label>
                                <p class="sm:col-span-2 text-xs text-slate-500">Pick the time from the time picker (hours and minutes). Reservations must start and end after 5:00 AM.</p>
                            </div>
                            <div class="rounded-xl border border-sky-200 bg-white p-3" data-revision-calendar data-calendar-embed-url="{{ route('calendar.embed') }}" data-request-id="{{ $request->id }}">
                                    <p class="text-sm font-semibold text-sky-900">Check facility calendar</p>
                                    <p class="mt-0.5 text-xs text-slate-500">Opens the calendar for each ticked facility with the dates and times above.</p>
                                    <div class="mt-2 flex flex-wrap gap-2" data-revision-calendar-buttons></div>
                                </div>
                            <label class="block text-sm font-medium text-slate-700">Reason for rescheduling
                                <textarea name="revision_reason" minlength="10" maxlength="1000" required class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2" placeholder="Explain why this reservation needs to be rescheduled."></textarea>
                            </label>
                            <div class="rounded-xl border border-amber-200 bg-white p-3">
                                <label class="flex items-start gap-2 text-sm font-medium text-slate-800">
                                    <input type="checkbox" name="memorandum_priority" value="1" class="mt-0.5 rounded border-slate-300">
                                    <span>Required transfer due to a CHED, OP, or OVP memorandum</span>
                                </label>
                                <select name="memorandum_office" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                                    <option value="">Select the issuing office if applicable</option>
                                    <option value="CHED">CHED</option>
                                    <option value="OP">Office of the President (OP)</option>
                                    <option value="OVP">Office of the Vice President (OVP)</option>
                                </select>
                                <p class="mt-1 text-xs text-slate-500">The requestor will be informed but cannot veto a memorandum-priority transfer. Affected custodians must still confirm.</p>
                            </div>
                            <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                                <button type="button" id="cancel-reschedule-form" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Cancel</button>
                                <button type="submit" class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Send Suggested Schedule</button>
                            </div>
                            <p id="reschedule-feedback" class="hidden rounded-xl px-3 py-2 text-sm" role="status" aria-live="polite"></p>
                        </form>
                    @elseif($request->status === 'rejected')
                        <div class="rounded-2xl bg-red-50 border border-red-200 p-4">
                            <div class="flex items-center gap-3">
                                <svg class="w-6 h-6 text-red-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l-2-2m0 0l-2-2m2 2l2-2m-2 2l-2 2"/>
                                </svg>
                                <div>
                                    <p class="text-sm font-semibold text-red-900">Request Declined</p>
                                    <p class="text-xs text-red-700">This request was declined and cannot be resubmitted.</p>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>

                    <div style="margin-top: 16px;" class="rounded-2xl bg-slate-50 border border-slate-200 p-4">
                        <p class="text-sm font-semibold text-slate-700">Custodial Endorsement Summary</p>
                        @php
                            $endorsementBadge = fn (string $status): string => match ($status) {
                                'approved' => 'bg-emerald-100 text-emerald-700',
                                'revision_requested', 'needs_reschedule' => 'bg-orange-100 text-orange-700',
                                'rejected' => 'bg-red-100 text-red-700',
                                'unassigned' => 'bg-amber-100 text-amber-800',
                                default => 'bg-slate-100 text-slate-700',
                            };
                            $endorsementLabel = fn (string $status): string => match ($status) {
                                'revision_requested' => 'Revision requested',
                                'needs_reschedule' => 'Needs reschedule',
                                'unassigned' => 'No custodian',
                                default => ucfirst(str_replace('_', ' ', $status)),
                            };
                        @endphp
                        {{-- FIX-004-DEC11: one entry per custodian (by user ID), each responsibility and item listed with its own status. --}}
                        <div class="mt-3 space-y-2" data-endorsement-summary>
                            @forelse($custodialEndorsementGroups ?? [] as $group)
                                <div class="rounded-xl border border-slate-200 bg-white px-3 py-2.5" data-endorsement-custodian="{{ $group['user_id'] ?? 'unassigned' }}">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="min-w-0 truncate text-sm font-semibold text-slate-800">{{ $group['name'] }}</span>
                                        <span class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold {{ $endorsementBadge($group['status']) }}" data-endorsement-overall="{{ $group['status'] }}">{{ $endorsementLabel($group['status']) }}</span>
                                    </div>
                                    @foreach($group['roles'] as $role => $items)
                                        <div class="mt-2 border-t border-slate-100 pt-2">
                                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ $role }}</p>
                                            <ul class="mt-1 space-y-1">
                                                @foreach($items as $endorsementItem)
                                                    <li class="flex items-start justify-between gap-2 text-sm text-slate-700" data-endorsement-item="{{ $endorsementItem['label'] }}" data-endorsement-status="{{ $endorsementItem['status'] }}">
                                                        <span class="min-w-0">
                                                            {{ $role === \App\Support\CustodialEndorsements::VENUE ? 'Facility: ' : '' }}{{ $endorsementItem['label'] }}
                                                            @if($endorsementItem['note'])
                                                                <span class="block text-xs text-slate-500">{{ $endorsementItem['note'] }}</span>
                                                            @endif
                                                        </span>
                                                        <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $endorsementBadge($endorsementItem['status']) }}">{{ $endorsementLabel($endorsementItem['status']) }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endforeach
                                </div>
                            @empty
                                <p class="text-xs text-slate-500">No assigned custodians are available for this request.</p>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- FIX-01-DEC: separate statuses (approval, event, equipment return, activity proposal). --}}
    <section style="margin-bottom: 24px !important;" class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm" aria-label="Request status" data-status-summary>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach([
                'approval' => 'Reservation Approval',
                'event' => 'Event Status',
                'equipment' => 'Equipment Return',
                'proposal' => 'Activity Proposal',
            ] as $statusKey => $statusTitle)
                @php
                    $card = $statusSummary[$statusKey];
                    $cardTone = match ($card['tone']) {
                        'emerald' => 'bg-emerald-100 text-emerald-800 ring-emerald-200',
                        'rose' => 'bg-rose-100 text-rose-800 ring-rose-200',
                        'amber' => 'bg-amber-100 text-amber-900 ring-amber-200',
                        'sky' => 'bg-sky-100 text-sky-800 ring-sky-200',
                        default => 'bg-slate-100 text-slate-700 ring-slate-200',
                    };
                @endphp
                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5" data-status-card="{{ $statusKey }}">
                    <p class="text-xs font-semibold uppercase tracking-[0.2em] text-slate-500">{{ $statusTitle }}</p>
                    <span class="mt-3 inline-flex rounded-full px-3 py-1 text-sm font-semibold ring-1 {{ $cardTone }}" data-status-label>{{ $card['label'] }}</span>
                    @if($statusKey === 'approval' && in_array((int) $request->id, \App\Services\SupplyOfficeDecisions::needsResolutionIds(), true))
                        <span class="mt-2 inline-flex rounded-full bg-rose-100 px-2.5 py-1 text-xs font-semibold text-rose-800 ring-1 ring-rose-200" data-needs-resolution>Needs Resolution</span>
                    @endif
                    @if($card['detail'])
                        <p class="mt-2 text-sm text-slate-600">{{ $card['detail'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="mt-4 text-xs text-slate-500">Requested {{ $requestDateLabel }}@if($lastUpdatedLabel) · Last updated {{ $lastUpdatedLabel }}@endif</p>
    </section>

    @php
        $includedEquipmentCount = array_sum(array_map('count', $venueIncludedEquipment));
        $additionalEquipmentCount = count($additionalEquipmentItems);
    @endphp
    @if($request->isOutsiderInquiry())
        @include('requestor.partials.outsider-inquiry-panel')
    @endif
    <section aria-labelledby="reservation-details-heading" style="margin-bottom: 24px !important;" class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex items-center gap-3 border-b border-slate-200 pb-5">
            <div class="rounded-2xl bg-emerald-100 p-3 text-emerald-700">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 011.707.293l5.414 5.414a2 2 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            </div>
            <div>
                <h2 id="reservation-details-heading" class="text-lg font-semibold text-slate-900">Reservation Details</h2>
                <p class="mt-1 text-sm text-slate-500">Submitted request information</p>
            </div>
        </div>

        <div class="divide-y divide-slate-200">
            <section aria-labelledby="requestor-information-heading" class="py-6">
                <h3 id="requestor-information-heading" class="mb-4 text-sm font-semibold text-slate-800">Requestor Information</h3>
                <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Control Number</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->control_number }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Requestor</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->user?->name ?? $request->requester?->name ?? '-' }}</dd>
                        <dd class="mt-1 text-xs text-slate-500">{{ $request->requester?->position ?? 'Position not provided' }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Department</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->department ?: '-' }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Organization</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->requester?->office_or_organization ?: '-' }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Contact Number</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->requester?->contact_number ?: 'Not provided' }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Request Priority</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $requestPriorityLabel }}</dd>
                    </div>
                </dl>
            </section>

            <section aria-labelledby="activity-information-heading" class="py-6">
                <h3 id="activity-information-heading" class="mb-4 text-sm font-semibold text-slate-800">Activity &amp; Schedule</h3>
                <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs font-medium text-slate-500">Activity Name</dt>
                        <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->name_of_activity }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs font-medium text-slate-500">Purpose</dt>
                        <dd class="mt-1 whitespace-pre-line break-words text-sm text-slate-800">{{ $request->purpose ?: $request->notes ?: 'No purpose details provided.' }}</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs font-medium text-slate-500">Facility &amp; Schedule</dt>
                        <dd class="mt-2 space-y-3">
                            @forelse($venueScheduleSummaries as $schedule)
                                <div class="flex flex-col gap-1 border-b border-slate-200 pb-3 last:border-0 last:pb-0 sm:flex-row sm:items-baseline sm:justify-between">
                                    <span class="text-sm font-semibold text-slate-900">{{ $schedule['venue'] }}</span>
                                    <span class="text-sm text-slate-600">{{ $schedule['label'] }} | {{ $schedule['duration'] }}</span>
                                </div>
                            @empty
                                <span class="text-sm text-slate-500">{{ implode(', ', $venueNames) ?: 'Facility or schedule not specified' }}</span>
                            @endforelse
                        </dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Expected Participants</dt>
                        <dd class="mt-1 text-sm font-semibold text-slate-900">{{ $request->expected_participants }}</dd>
                    </div>
                </dl>
            </section>

            <section aria-labelledby="equipment-heading" class="py-6">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h3 id="equipment-heading" class="text-sm font-semibold text-slate-800">Equipment</h3>
                    <div class="flex flex-wrap items-center gap-2 text-xs font-medium text-slate-600">
                        <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-700 ring-1 ring-emerald-200">{{ $includedEquipmentCount }} included</span>
                        <span class="rounded-full bg-violet-50 px-2.5 py-1 text-violet-700 ring-1 ring-violet-200">{{ $additionalEquipmentCount }} additional</span>
                    </div>
                </div>
                <div class="space-y-5">
                    @if(!empty($venueIncludedEquipment))
                        <div>
                            <div class="mb-3 flex flex-wrap items-center gap-2">
                                <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.2em] text-emerald-700">Provided with facility</span>
                                <p class="text-xs text-slate-500">Comes with the facility; not taken from the equipment inventory. Its custodian is informed.</p>
                            </div>
                            <div class="grid gap-3 md:grid-cols-2">
                                @foreach($venueIncludedEquipment as $venueName => $venueEquipment)
                                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4">
                                        <p class="mb-3 text-xs font-semibold text-slate-600">{{ $venueName }}</p>
                                        <div class="flex flex-wrap gap-2">
                                            @foreach($venueEquipment as $equipmentName => $providedQuantity)
                                                <span class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-xs font-medium text-emerald-800 ring-1 ring-emerald-200" data-provided-item>
                                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                    {{ $equipmentName }} × {{ $providedQuantity }}
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @if(!empty($additionalEquipmentItems))
                        <div>
                            <div class="mb-3 flex flex-wrap items-center gap-2">
                                <span class="rounded-full bg-violet-100 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.2em] text-violet-700">Additional requested</span>
                                <p class="text-xs text-slate-500">Requested beyond what the facility provides.</p>
                            </div>
                            <dl class="divide-y divide-violet-100 rounded-xl border border-violet-200 bg-violet-50/60 px-4">
                                @foreach($additionalEquipmentItems as $e)
                                    <div class="flex items-center justify-between gap-3 py-3">
                                        <dt class="text-sm font-medium text-slate-900">
                                            {{ $e }}
                                            @if(count($additionalEquipmentAllocations) > 1)
                                                <span class="mt-0.5 block text-xs font-normal text-slate-500">
                                                    @foreach($additionalEquipmentAllocations as $allocVenue => $allocItems)
                                                        @if(!empty($allocItems[$e]))
                                                            <span class="mr-2 whitespace-nowrap">{{ $allocVenue }}: {{ $allocItems[$e] }}</span>
                                                        @endif
                                                    @endforeach
                                                </span>
                                            @endif
                                        </dt>
                                        <dd class="shrink-0 rounded-full bg-white px-3 py-1 text-xs font-semibold text-slate-700 ring-1 ring-slate-200">{{ count($additionalEquipmentAllocations) > 1 ? 'Total ' : 'Qty ' }}{{ $additionalEquipmentQuantities[$e] ?? (!empty($equipmentQuantities[$e]) ? $equipmentQuantities[$e] : 1) }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    @elseif(empty($venueIncludedEquipment))
                        <p class="rounded-xl border border-dashed border-slate-300 bg-slate-50 p-4 text-sm text-slate-500">No equipment requested.</p>
                    @else
                        <p class="text-sm text-slate-500">No additional equipment requested.</p>
                    @endif
                </div>
            </section>

            <section aria-labelledby="special-instructions-heading" class="py-6">
                <h3 id="special-instructions-heading" class="mb-3 text-sm font-semibold text-slate-800">Special Instructions</h3>
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
                    <div class="space-y-2">
                    @if($request->venue_notes)
                        <p><span class="font-semibold text-slate-900">Facility Notes:</span> {{ $request->venue_notes }}</p>
                    @endif
                    @if($request->equipment_notes)
                        <p><span class="font-semibold text-slate-900">Equipment Notes:</span> {{ $request->equipment_notes }}</p>
                    @endif
                    @if($request->other_venue)
                        <p><span class="font-semibold text-slate-900">Other Facility:</span> {{ $request->other_venue }}</p>
                    @endif
                    @if($request->is_emergency && $request->emergency_justification)
                        <p><span class="font-semibold text-amber-700">Urgent Processing Reason:</span> {{ $request->emergency_justification }}</p>
                        @if(data_get($request->document_metadata, 'urgent_priority.office'))
                            <p><span class="font-semibold text-amber-700">Issuing Priority Office:</span> {{ data_get($request->document_metadata, 'urgent_priority.office') }}</p>
                        @endif
                    @endif
                    @if(!$request->venue_notes && !$request->equipment_notes && !$request->other_venue && !($request->is_emergency && $request->emergency_justification))
                        <p class="text-slate-500">No special instructions provided.</p>
                    @endif
                    </div>
                </div>
            </section>

            @if(!empty($requestDocuments))
                <section aria-labelledby="request-documents-heading" class="py-6 last:pb-0">
                    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                        <div class="flex items-start gap-3"><div class="rounded-xl bg-blue-100 p-2.5 text-blue-700"><svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0013.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg></div>
                            <div><h3 id="request-documents-heading" class="text-sm font-semibold text-slate-800">{{ $isOutsiderRequest ? 'Request Documents' : 'Document Attachment' }}</h3><dl class="mt-3 space-y-3">
                                @foreach($requestDocuments as $document)<div><dt class="text-xs font-medium text-slate-500">{{ $document['label'] }}</dt><dd class="mt-1 break-all text-sm font-medium text-slate-900">{{ $document['filename'] }}</dd></div>@endforeach
                            </dl></div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @foreach($requestDocuments as $document)
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" data-proposal-url="{{ route('request.proposal', ['id' => $request->id, 'document' => $document['type']]) }}" data-proposal-pdf="{{ $document['is_pdf'] ? 'true' : 'false' }}" onclick="openProposalPreview(this)" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50"><svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>Preview {{ $document['label'] }}</button>
                                    <a href="{{ route('request.proposal.download', ['id' => $request->id, 'document' => $document['type']]) }}" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700"><svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414A2 2 0 0119 10v9a2 2 0 01-2 2z"/></svg>Download {{ $document['label'] }}</a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </div>
    </section>

    <div id="proposal-preview-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/75 p-4" role="dialog" aria-modal="true" aria-labelledby="proposal-preview-title">
        <div class="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <h2 id="proposal-preview-title" class="text-lg font-semibold text-slate-900">Document Preview</h2>
                <button type="button" onclick="closeProposalPreview()" class="rounded-full px-3 py-1 text-2xl leading-none text-slate-500 hover:bg-slate-100" aria-label="Close preview">&times;</button>
            </div>
            <div id="proposal-preview-content" class="min-h-[60vh] overflow-auto bg-slate-100 p-4"></div>
        </div>
    </div>

    <div style="margin-bottom: 24px !important;" class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex items-center gap-2 text-sm font-semibold uppercase tracking-[0.24em] text-slate-500">
            <svg class="h-4 w-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            Approval Information
        </div>
        <div class="mt-5 rounded-[24px] border border-slate-200 bg-slate-50 p-5">
            <div class="flex items-start gap-3">
                <div class="rounded-2xl {{ $approverTone === 'emerald' ? 'bg-emerald-100 text-emerald-700' : ($approverTone === 'rose' ? 'bg-rose-100 text-rose-700' : ($approverTone === 'slate' ? 'bg-slate-200 text-slate-700' : 'bg-amber-100 text-amber-700')) }} p-3">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                </div>
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.2em] text-slate-500">{{ $approvalStatusLabel }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{{ $approvalTitle }}</p>
                    <p class="mt-1 text-sm text-slate-600">{{ $approvalBody }}</p>
                    @if($request->status === 'pending' && $pendingCustodianNames !== '')
                        <p class="mt-2 text-sm text-slate-700"><span class="font-semibold">Assigned reviewer(s):</span> {{ $pendingCustodianNames }}</p>
                    @endif
                    @if(auth()->user()->isRequestor() && $request->status === 'approved')
                        <p class="mt-3 text-sm font-semibold text-emerald-700">Your approved request is ready for pickup from the Supply Office.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- DEC15-001 §4: the Draft/Final Copy track is for internal requestors only. --}}
    @if(\App\Services\ActivityProposals::enabled() && auth()->check() && ! $isOutsiderRequest && ! $request->isOutsiderInquiry())
        @include('requestor.partials.activity-proposal')
    @endif

    @php
        $administrativeDecisions = $request->histories()
            ->whereIn('action', ['reservation_affected', 'alternative_venue_assigned', 'reservation_rescheduled', 'final_rejected', 'revision_requested'])
            ->orderByDesc('occurred_at')
            ->get()
            ->filter(fn ($entry) => $entry->action !== 'revision_requested' || str_starts_with((string) $entry->detail, 'Supply Office decision'));
    @endphp
    @if($administrativeDecisions->isNotEmpty())
        <section id="administrative-decisions" style="margin-bottom: 24px !important;" class="scroll-mt-24 rounded-[28px] border border-sky-200 bg-white p-6 shadow-sm" aria-labelledby="administrative-decisions-title">
            <h2 id="administrative-decisions-title" class="text-sm font-semibold uppercase tracking-[0.24em] text-sky-800">Administrative decisions</h2>
            <div class="mt-4 space-y-3">
                @foreach($administrativeDecisions as $decisionEntry)
                    <article class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm font-semibold text-slate-900">{{ match ($decisionEntry->action) {
                                'reservation_affected' => 'Reservation affected',
                                'alternative_venue_assigned' => 'Alternative facility assigned',
                                'reservation_rescheduled' => 'Reservation rescheduled',
                                'final_rejected' => 'Reservation declined',
                                default => 'Revision requested',
                            } }}</p>
                            <p class="text-xs text-slate-500">{{ \Carbon\Carbon::parse($decisionEntry->occurred_at)->format('M j, Y g:i A') }}</p>
                        </div>
                        <p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ $decisionEntry->detail }}</p>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <div style="margin-bottom: 24px !important;" class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex items-center gap-2 text-sm font-semibold uppercase tracking-[0.24em] text-slate-500">
            <svg class="h-4 w-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            Activity History
        </div>
        @php
            // FIX-004-DEC11: newest first; the latest five are shown and the rest stay available.
            $activityHistories = $request->histories()->with('user')->orderByDesc('occurred_at')->orderByDesc('id')->get();
            $activityLimit = 5;
            $activityHasMore = $activityHistories->count() > $activityLimit;
        @endphp
        <div class="mt-5 space-y-4" id="activity-history-list" data-activity-history data-activity-total="{{ $activityHistories->count() }}">
            @forelse($activityHistories as $history)
                @php
                    $isEquipmentReturn = $history->action === 'equipment_returned';
                    $historyDetail = (string) $history->detail;
                    if ($history->action === 'availability_confirmed') {
                        $historyDetail = str_replace('\\n', "\n", $historyDetail);
                    }
                    $custodianReturnData = $history->user_id
                        ? (($request->equipment_returned_items ?? [])[(string) $history->user_id] ?? [])
                        : [];
                    $isCompletedReturn = $isEquipmentReturn && (
                        str_contains($historyDetail, 'Equipment return completed')
                        || (str_contains($historyDetail, 'Equipment return recorded by custodian ID:')
                            && in_array($request->equipment_returned_status, ['returned', 'fulfilled'], true))
                    );

                    if ($isEquipmentReturn && str_contains($historyDetail, 'Equipment return recorded by custodian ID:')) {
                        $legacyReturnParts = collect($custodianReturnData['equipment'] ?? [])
                            ->filter(fn ($quantity) => (int) $quantity > 0)
                            ->map(fn ($quantity, $itemName) => $itemName . ' × ' . (int) $quantity)
                            ->values()
                            ->all();
                        $legacyDamagedParts = collect($custodianReturnData['damaged'] ?? [])
                            ->filter(fn ($quantity) => (int) $quantity > 0)
                            ->map(fn ($quantity, $itemName) => $itemName . ' × ' . (int) $quantity)
                            ->values()
                            ->all();
                        $legacyMissingParts = collect($custodianReturnData['missing'] ?? [])
                            ->filter(fn ($quantity) => (int) $quantity > 0)
                            ->map(fn ($quantity, $itemName) => $itemName . ' × ' . (int) $quantity)
                            ->values()
                            ->all();

                        $historyDetail = 'Returned: ' . ($legacyReturnParts !== [] ? implode(', ', $legacyReturnParts) : 'none');
                        if ($legacyDamagedParts !== []) {
                            $historyDetail .= '. Damaged: ' . implode(', ', $legacyDamagedParts);
                        }
                        if ($legacyMissingParts !== []) {
                            $historyDetail .= '. Missing: ' . implode(', ', $legacyMissingParts);
                        }
                        $historyDetail .= '.';
                    }

                    $historyCardClass = $isEquipmentReturn
                        ? ($isCompletedReturn ? 'border-emerald-200 bg-emerald-50/60' : 'border-amber-200 bg-amber-50/60')
                        : 'border-slate-200 bg-slate-50';
                    // Status icon and colour for this entry (display only).
                    $historyStatus = \App\Support\ActivityStatus::forAction((string) $history->action, $isEquipmentReturn ? $isCompletedReturn : null);
                    $historyIconClass = \App\Support\ActivityStatus::TONES[$historyStatus];
                    $historyDetailClass = $isEquipmentReturn
                        ? ($isCompletedReturn ? 'text-emerald-800' : 'text-amber-900')
                        : 'text-slate-600';
                @endphp
                <div class="{{ $loop->index >= $activityLimit ? 'hidden' : 'flex' }} gap-4 rounded-[24px] border p-4 {{ $historyCardClass }}" data-activity-entry @if($loop->index >= $activityLimit) data-activity-extra @endif>
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full shadow-sm {{ $historyIconClass }}" data-activity-status="{{ $historyStatus }}" title="{{ \App\Support\ActivityStatus::LABELS[$historyStatus] }}">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">{!! \App\Support\ActivityStatus::ICONS[$historyStatus] !!}</svg>
                        <span class="sr-only">{{ \App\Support\ActivityStatus::LABELS[$historyStatus] }}</span>
                    </div>
                    <div class="flex-1">
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm font-semibold {{ $isEquipmentReturn && $isCompletedReturn ? 'text-emerald-900' : 'text-slate-800' }}" data-history-title>{{ \App\Support\ActivityStatus::title((string) $history->action, $historyDetail) }}</p>
                            <p class="text-xs text-slate-500">{{ \Carbon\Carbon::parse($history->occurred_at)->format('M j, Y g:i A') }}</p>
                        </div>
                        @if($historyDetail !== '')
                            <p class="mt-1 whitespace-pre-line text-sm {{ $historyDetailClass }}">{{ $historyDetail }}</p>
                        @endif
                        @if($history->user)
                            <p class="mt-1 text-xs font-medium text-slate-500">Recorded by {{ $history->user->name }}@if($history->user->role_label) <span class="text-slate-400">· {{ $history->user->role_label }}</span>@endif</p>
                        @endif
                    </div>
                </div>
            @empty
                <div class="rounded-[24px] border border-dashed border-slate-300 bg-slate-50 p-8 text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <p class="mt-4 text-lg font-semibold text-slate-900">No activity history yet.</p>
                    <p class="mt-2 text-sm text-slate-600">This request has not recorded any workflow activity yet.</p>
                </div>
            @endforelse
        </div>
        @if($activityHasMore)
            <div class="mt-4 flex justify-center">
                <button type="button" data-activity-toggle aria-controls="activity-history-list" aria-expanded="false"
                        data-show-all-label="Show all {{ $activityHistories->count() }} activities" data-show-less-label="Show less"
                        class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-emerald-200 hover:bg-emerald-50 hover:text-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2">
                    <span data-activity-toggle-label>Show all {{ $activityHistories->count() }} activities</span>
                </button>
            </div>
            <script>
                (function () {
                    var button = document.currentScript.previousElementSibling.querySelector('[data-activity-toggle]');
                    var list = document.getElementById('activity-history-list');
                    if (!button || !list) { return; }
                    button.addEventListener('click', function () {
                        var expand = button.getAttribute('aria-expanded') !== 'true';
                        list.querySelectorAll('[data-activity-extra]').forEach(function (entry) { entry.classList.toggle('hidden', !expand); entry.classList.toggle('flex', expand); });
                        button.setAttribute('aria-expanded', expand ? 'true' : 'false');
                        button.querySelector('[data-activity-toggle-label]').textContent = expand ? button.dataset.showLessLabel : button.dataset.showAllLabel;
                    });
                })();
            </script>
        @endif
    </div>

</div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const params = new URLSearchParams(window.location.search);
        if (params.get('print') === '1') {
            window.print();
        }
    });

    function openProposalPreview(button) {
        const modal = document.getElementById('proposal-preview-modal');
        const content = document.getElementById('proposal-preview-content');
        const url = button.dataset.proposalUrl;
        content.innerHTML = button.dataset.proposalPdf === 'true'
            ? '<iframe src="' + url + '" title="Activity proposal document" class="h-[70vh] w-full border-0"></iframe>'
            : '<img src="' + url + '" alt="Activity proposal" class="mx-auto max-h-[70vh] max-w-full object-contain">';
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function closeProposalPreview() {
        const modal = document.getElementById('proposal-preview-modal');
        const content = document.getElementById('proposal-preview-content');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        content.replaceChildren();
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeProposalPreview();
        }
    });

    const rescheduleForm = document.getElementById('reschedule-form');
    // Unified workflow: the availability card's "Suggest a New Schedule" opens the same form.
    document.querySelectorAll('[data-open-supply-suggestion]').forEach((button) => button.addEventListener('click', () => {
        rescheduleForm?.classList.remove('hidden');
        rescheduleForm?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }));
    const openRescheduleButton = document.getElementById('open-reschedule-form');
    const cancelRescheduleButton = document.getElementById('cancel-reschedule-form');
    const rescheduleFeedback = document.getElementById('reschedule-feedback');
    const venueRescheduleForm = document.getElementById('venue-reschedule-form');
    const openVenueRescheduleButton = document.getElementById('open-venue-reschedule-form');
    const cancelVenueRescheduleButton = document.getElementById('cancel-venue-reschedule-form');
    const venueRescheduleFeedback = document.getElementById('venue-reschedule-feedback');

    // REQ-08: "Check venue calendar" buttons follow the ticked venues and typed dates/times.
    document.querySelectorAll('[data-revision-calendar]').forEach((panel) => {
        const form = panel.closest('form');
        const container = panel.querySelector('[data-revision-calendar-buttons]');
        if (!form || !container) return;
        const render = () => {
            const value = (name) => form.querySelector(`[name="${name}"]`)?.value || '';
            const venues = [...form.querySelectorAll('[data-revision-venue]:checked')].map((input) => input.value);
            container.replaceChildren();
            if (venues.length === 0) {
                const note = document.createElement('span');
                note.className = 'text-xs text-slate-500';
                note.textContent = 'Select a facility to check its calendar.';
                container.appendChild(note);
                return;
            }
            venues.forEach((venue) => {
                const url = new URL(panel.dataset.calendarEmbedUrl, window.location.origin);
                const params = {
                    venue,
                    date: value('start_date'),
                    start_date: value('start_date'),
                    end_date: value('end_date') || value('start_date'),
                    start_time: value('start_time').slice(0, 5),
                    end_time: value('end_time').slice(0, 5),
                    request_id: panel.dataset.requestId,
                };
                Object.entries(params).forEach(([key, val]) => { if (val) url.searchParams.set(key, val); });
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.venueCalendarOpen = '';
                button.dataset.venueCalendarUrl = url.pathname + url.search;
                button.dataset.venueCalendarTitle = `Availability calendar for ${venue}`;
                button.setAttribute('aria-haspopup', 'dialog');
                button.setAttribute('aria-controls', 'staff-venue-calendar-modal');
                button.className = 'inline-flex items-center gap-1.5 rounded-lg border border-sky-200 bg-white px-2.5 py-1.5 text-xs font-semibold text-sky-800 shadow-sm hover:bg-sky-50';
                button.textContent = venue;
                container.appendChild(button);
            });
        };
        form.addEventListener('change', render);
        form.addEventListener('input', render);
        render();
    });

    const requireRevisionVenue = (form, feedback) => {
        if (!form || form.querySelector('[data-revision-venue]:checked')) return true;
        if (feedback) {
            feedback.textContent = 'Choose at least one facility.';
            feedback.className = 'rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800';
        }
        return false;
    };

    openRescheduleButton?.addEventListener('click', () => {
        rescheduleForm?.classList.remove('hidden');
        openRescheduleButton.classList.add('hidden');
    });

    cancelRescheduleButton?.addEventListener('click', () => {
        rescheduleForm?.reset();
        rescheduleForm?.classList.add('hidden');
        openRescheduleButton?.classList.remove('hidden');
        rescheduleFeedback?.classList.add('hidden');
    });

    openVenueRescheduleButton?.addEventListener('click', () => {
        venueRescheduleForm?.classList.remove('hidden');
        openVenueRescheduleButton.classList.add('hidden');
        venueRescheduleForm?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });

    cancelVenueRescheduleButton?.addEventListener('click', () => {
        venueRescheduleForm?.reset();
        venueRescheduleForm?.classList.add('hidden');
        openVenueRescheduleButton?.classList.remove('hidden');
        venueRescheduleFeedback?.classList.add('hidden');
    });

    venueRescheduleForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (venueRescheduleForm.dataset.submitting === '1') {
            return;
        }
        if (!requireRevisionVenue(venueRescheduleForm, venueRescheduleFeedback)) {
            return;
        }

        const submitButton = venueRescheduleForm.querySelector('button[type="submit"]');
        const confirmation = await Swal.fire({
            title: 'Send this new schedule?',
            text: 'The requestor and affected custodians will be notified. The current schedule stays in place until the proposal is confirmed.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Send proposal',
            cancelButtonText: 'Review details',
            confirmButtonColor: '#d97706',
            cancelButtonColor: '#64748b',
        });
        if (!confirmation.isConfirmed) {
            return;
        }

        venueRescheduleForm.dataset.submitting = '1';
        submitButton.disabled = true;
        submitButton.textContent = 'Sending...';
        venueRescheduleFeedback.className = 'hidden rounded-xl px-3 py-2 text-sm';

        try {
            const response = await fetch(venueRescheduleForm.action, {
                method: 'POST',
                body: new FormData(venueRescheduleForm),
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const validationMessage = Object.values(payload.errors || {}).flat()[0];
                throw new Error(validationMessage || payload.message || 'Unable to send the suggested schedule. Please review the details and try again.');
            }

            const successMessage = payload.message || 'The suggested schedule has been sent to the requestor and affected custodians.';
            await Swal.fire({
                title: 'Suggested schedule sent',
                text: successMessage,
                icon: 'success',
                confirmButtonText: 'View updated request',
                confirmButtonColor: '#059669',
                allowOutsideClick: false,
                allowEscapeKey: false,
            });
            window.location.reload();
        } catch (error) {
            venueRescheduleFeedback.textContent = error instanceof Error ? error.message : 'Unable to send the suggested schedule. Please try again.';
            venueRescheduleFeedback.className = 'rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800';
            submitButton.disabled = false;
            submitButton.textContent = 'Send Suggested Schedule';
            venueRescheduleForm.dataset.submitting = '0';
            venueRescheduleFeedback.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });

    rescheduleForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (rescheduleForm.dataset.submitting === '1') {
            return;
        }

        if (!requireRevisionVenue(rescheduleForm, rescheduleFeedback)) {
            return;
        }
        const submitButton = rescheduleForm.querySelector('button[type="submit"]');
        const selectedVenues = Array.from(rescheduleForm.querySelectorAll('[data-revision-venue]:checked'))
            .map((input) => input.value.trim());
        const confirmation = await Swal.fire({
            title: 'Send this suggested schedule?',
            text: [
                `Request: ${rescheduleForm.dataset.requestControlNumber}`,
                `${selectedVenues.length === 1 ? 'Facility' : 'Facilities'}: ${selectedVenues.join(', ')}`,
                `Schedule: ${rescheduleForm.querySelector('[name="start_date"]').value} to ${rescheduleForm.querySelector('[name="end_date"]').value}`,
                `Time: ${rescheduleForm.querySelector('[name="start_time"]').value}–${rescheduleForm.querySelector('[name="end_time"]').value}`,
                'The current booking stays active until all required people confirm.'
            ].join('\n'),
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, send proposal',
            cancelButtonText: 'Review details',
            confirmButtonColor: '#d97706',
            cancelButtonColor: '#64748b',
        });
        if (!confirmation.isConfirmed) {
            return;
        }

        rescheduleForm.dataset.submitting = '1';
        submitButton.disabled = true;
        submitButton.textContent = 'Sending...';
        rescheduleFeedback.className = 'hidden rounded-xl px-3 py-2 text-sm';

        try {
            const response = await fetch(rescheduleForm.action, {
                method: 'POST',
                body: new FormData(rescheduleForm),
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json'
                }
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const validationMessage = Object.values(payload.errors || {}).flat()[0];
                throw new Error(validationMessage || payload.message || 'Unable to send the suggested schedule. Please review the details and try again.');
            }

            const successMessage = payload.message || 'The suggested schedule has been sent to the requestor and affected custodians.';
            submitButton.textContent = 'Suggested schedule sent';
            await Swal.fire({
                title: 'Suggested schedule sent',
                text: successMessage,
                icon: 'success',
                confirmButtonText: 'View updated request',
                confirmButtonColor: '#059669',
                allowOutsideClick: false,
                allowEscapeKey: false,
            });
            window.location.reload();
        } catch (error) {
            rescheduleFeedback.textContent = error instanceof Error ? error.message : 'Unable to send the suggested schedule. Please try again.';
            rescheduleFeedback.className = 'rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800';
            submitButton.disabled = false;
            submitButton.textContent = 'Send Suggested Schedule';
            rescheduleForm.dataset.submitting = '0';
            rescheduleFeedback.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });

    async function handleFinalApproval(event) {
        event.preventDefault();
        const form = event.target.closest('.approval-form');
        const button = event.target;

        const result = await Swal.fire({
            title: 'Confirm Final Approval',
            text: 'Are you sure you want to grant final approval for this request? This will finalize the facility and equipment release.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, Approve Request',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#059669',
            cancelButtonColor: '#9CA3AF',
            reverseButtons: false
        });

        if (result.isConfirmed) {
            button.disabled = true;
            button.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Processing...';

            try {
                form.submit();

                // Show success after brief delay for form submission
                setTimeout(() => {
                    Swal.fire({
                        title: 'Success!',
                        text: 'Request approved successfully!',
                        icon: 'success',
                        confirmButtonColor: '#059669',
                        allowOutsideClick: false,
                        allowEscapeKey: false
                    }).then(() => {
                        form.submit();
                    });
                }, 500);
            } catch (error) {
                button.disabled = false;
                button.innerHTML = 'Final Approval';
                await Swal.fire({
                    title: 'Error',
                    text: 'An error occurred: ' + error.message,
                    icon: 'error',
                    confirmButtonColor: '#059669'
                });
            }
        }
    }

    async function handleDecline(event) {
        event.preventDefault();
        const form = event.target.closest('.decline-form');
        const button = event.target;

        const result = await Swal.fire({
            title: 'Decline Request',
            text: 'Are you sure you want to decline this request?',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Decline',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#DC2626',
            cancelButtonColor: '#9CA3AF',
            reverseButtons: false
        });

        if (result.isConfirmed) {
            button.disabled = true;
            button.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Processing...';

            try {
                form.submit();

                // Show success after brief delay for form submission
                setTimeout(() => {
                    Swal.fire({
                        title: 'Success!',
                        text: 'Request declined successfully!',
                        icon: 'success',
                        confirmButtonColor: '#059669',
                        allowOutsideClick: false,
                        allowEscapeKey: false
                    }).then(() => {
                        form.submit();
                    });
                }, 500);
            } catch (error) {
                button.disabled = false;
                button.innerHTML = 'Decline';
                await Swal.fire({
                    title: 'Error',
                    text: 'An error occurred: ' + error.message,
                    icon: 'error',
                    confirmButtonColor: '#059669'
                });
            }
        }
    }
</script>

@endsection