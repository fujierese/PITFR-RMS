<?php
namespace App\Notifications;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use App\Notifications\Concerns\QueuesMailAfterCommit;
use App\Models\FacilityRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use App\Notifications\Concerns\UsesWorkflowNotificationChannels;

class RequestStatusChanged extends Notification implements ShouldQueueAfterCommit
{
    use Queueable, QueuesMailAfterCommit;
    use UsesWorkflowNotificationChannels;

    public function __construct(
        public FacilityRequest $facilityRequest,
        public string $status,
        public string $notes = '',
        public ?string $actor = null,
        public ?string $venueCustodian = null,
        public array $equipmentCustodians = [],
        public ?string $supplyOffice = null,
        public ?string $conflictReason = null
    ) {}

    public function via($notifiable): array
    {
        return $this->workflowChannels($notifiable, ['database', 'broadcast', 'mail']);
    }

    /**
     * Build the consolidated notification message
     */
    private function humanizeStatus(string $status): string
    {
        $statusMap = [
            'needs_revision' => 'Needs revision',
            'needs_reschedule' => 'Needs reschedule',
            'venue_availability_unavailable' => 'Facility unavailable',
            'venue_approved' => 'Facility approved',
            'equipment_approved' => 'Equipment approved',
            'equipment_declined' => 'Equipment declined',
            'equipment_issue_reported' => 'Equipment issue reported',
            'final_approved' => 'Final approved',
            'request_cancelled' => 'Request cancelled',
            'equipment_returned' => 'Equipment returned',
            'review_reminder' => 'Review reminder',
            'review_escalation' => 'Review overdue',
            'request_expired' => 'Request expired',
        ];

        return $statusMap[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    private function approvalActors(): array
    {
        $actors = [];

        if ($this->venueCustodian) {
            $actors[] = $this->venueCustodian;
        }

        foreach ($this->equipmentCustodians as $equipmentCustodian) {
            $actors[] = $equipmentCustodian;
        }

        if ($this->supplyOffice) {
            $actors[] = $this->supplyOffice;
        }

        return array_values(array_filter($actors));
    }

    private function approvalActorText(): string
    {
        $actors = $this->approvalActors();

        if ($actors === []) {
            return '';
        }

        if (count($actors) === 1) {
            return $actors[0];
        }

        $lastActor = array_pop($actors);
        return implode(', ', $actors) . ', and ' . $lastActor;
    }

    private function statusActionWord(): string
    {
        return in_array($this->status, ['approved', 'venue_approved', 'equipment_approved'], true)
            ? 'approved'
            : 'rejected';
    }

    private function notificationTitle(): string
    {
        $titleMap = [
            'new_request' => 'New Request Submitted',
            'request_submitted' => 'Reservation Submitted',
            'approved' => 'Request Approved',
            'rejected' => 'Request Rejected',
            'needs_reschedule' => 'Request Rescheduled',
            'needs_revision' => 'Request Needs Revision',
            'venue_availability_unavailable' => 'Facility Unavailable',
            'request_cancelled' => 'Request Cancelled',
            'venue_approved' => 'Facility Approved',
            'equipment_approved' => 'Equipment Approved',
            'equipment_declined' => 'Equipment Declined',
            'equipment_issue_reported' => 'Equipment Issue Reported',
            'equipment_returned' => 'Equipment Returned',
            'change_requested' => 'Request Updated',
            'change_request_rejected' => 'Change Request Rejected',
            // B.8: outsider inquiry workflow.
            'outsider_inquiry_submitted' => 'New Outsider Inquiry',
            'outsider_inquiry_forwarded' => 'Inquiry Forwarded to Facility Custodian',
            'outsider_inquiry_endorsed' => 'Inquiry Endorsed by Facility Custodian',
            'outsider_inquiry_not_endorsed' => 'Inquiry Not Endorsed by Facility Custodian',
            'outsider_inquiry_custodian_reviewed' => 'Inquiry Reviewed by Facility Custodian',
            'outsider_availability_verified' => 'Availability Verified — Awaiting Final Approval',
            'outsider_inquiry_approved' => 'Final Approval Granted, Subject to Requirements',
            'outsider_requirements_sent' => 'Request Letter Requirements',
            'outsider_requirements_reported' => 'Requirements Completion Reported',
            'outsider_reservation_confirmed' => 'Outsider Reservation Confirmed',
        ];

        return $titleMap[$this->status] ?? ucfirst(str_replace('_', ' ', $this->status));
    }

    private function buildRoleAwareBody($notifiable = null): string
    {
        $recipientType = $this->determineRecipientType($notifiable);
        $controlNumber = $this->facilityRequest->control_number;
        $actorText = $this->approvalActorText();

        return match ($this->status) {
            'approved', 'venue_approved', 'equipment_approved' => $recipientType === 'requestor'
                ? ($actorText !== '' ? "Your request was approved by {$actorText}." : 'Your request was approved.')
                : ($actorText !== '' ? "Request {$controlNumber} was approved by {$actorText}." : "Request {$controlNumber} was approved."),
            'rejected' => $recipientType === 'requestor'
                ? ($actorText !== '' ? "Your request was rejected by {$actorText}." : 'Your request was rejected.')
                : ($actorText !== '' ? "Request {$controlNumber} was rejected by {$actorText}." : "Request {$controlNumber} was rejected."),
            'needs_reschedule' => $recipientType === 'requestor'
                ? (($this->supplyOffice ? "Your request was rescheduled by {$this->supplyOffice}." : 'Your request was rescheduled.') )
                : (($this->supplyOffice ? "Request {$controlNumber} was rescheduled by {$this->supplyOffice}." : "Request {$controlNumber} was rescheduled.")),
            'venue_availability_unavailable' => $recipientType === 'requestor'
                ? 'The facility custodian marked the requested schedule unavailable. The Supply Office will coordinate an alternative.'
                : "The facility for request {$controlNumber} was marked unavailable and needs Supply Office coordination.",
            'needs_revision' => $recipientType === 'requestor'
                ? (($this->supplyOffice ? "Your request needs revision from {$this->supplyOffice}." : 'Your request needs revision.') )
                : (($this->supplyOffice ? "Request {$controlNumber} needs revision from {$this->supplyOffice}." : "Request {$controlNumber} needs revision.")),
            'request_cancelled' => $this->actor
                ? "Request {$controlNumber} was cancelled by {$this->actor}."
                : "Request {$controlNumber} was cancelled.",
            'equipment_returned' => "Equipment return status was updated for request {$controlNumber}.",
            'equipment_declined' => $recipientType === 'requestor'
                ? 'An equipment custodian declined some of the equipment you requested' . ($this->notes !== '' ? ": {$this->notes}" : '.') . ' Your request is not rejected; the Supply Office will decide how to proceed.'
                : "Equipment for request {$controlNumber} was declined" . ($this->actor ? " by {$this->actor}" : '') . ($this->notes !== '' ? ": {$this->notes}" : '.') . ' The reservation was not changed. Review the request.',
            'equipment_issue_reported' => "An equipment issue was reported on request {$controlNumber}" . ($this->actor ? " by {$this->actor}" : '') . ($this->notes !== '' ? ": {$this->notes}" : '.') . ' The reservation was not changed.',
            'change_requested' => $this->actor
                ? "A revision was requested by {$this->actor}."
                : 'A request revision was requested.',
            'change_request_rejected' => $this->actor
                ? "A change request was rejected by {$this->actor}."
                : 'A change request was rejected.',
            default => $this->buildConsolidatedMessage($notifiable),
        };
    }

    /** B.8: messages for the outsider inquiry steps; null for every other status. */
    private function outsiderInquiryMessage(string $recipientType): ?string
    {
        $no = $this->facilityRequest->control_number;
        $client = $recipientType === 'requestor';
        $by = $this->actor ? " ({$this->actor})" : '';

        return match ($this->status) {
            // DEC15-001 §2: the requestor's confirmation that the reservation was received.
            'request_submitted' => $this->facilityRequest->isOutsiderInquiry()
                ? "Your reservation inquiry {$no} was received. IGP will review it first; you will be notified at each step. Your reservation is not confirmed yet."
                : "Your reservation request {$no} was submitted. The facility custodian will check availability next; you will be notified at each step.",
            'outsider_inquiry_submitted' => "A new outsider reservation inquiry ({$no}) was submitted. Review it and forward it to the facility custodian.",
            'outsider_inquiry_forwarded' => $client
                ? "IGP reviewed your inquiry {$no} and forwarded it to the facility custodian to check availability."
                : "IGP forwarded outsider inquiry {$no} for facility availability review.",
            'outsider_inquiry_endorsed' => "The facility custodian{$by} endorsed outsider inquiry {$no}. It now needs the Supply Office's decision.",
            'outsider_inquiry_not_endorsed' => "The facility custodian{$by} did not endorse outsider inquiry {$no}"
                . ($this->notes !== '' ? ": {$this->notes}" : '.') . ' The Supply Office will decide.',
            'outsider_inquiry_custodian_reviewed' => "The facility custodian has reviewed your inquiry {$no}. The Supply Office will now make the decision.",
            'outsider_availability_verified' => "The Supply Office verified that the facility and schedule for your inquiry {$no} are available. The PIT Supply Office Admin makes the final decision next.",
            'outsider_inquiry_approved' => $client
                ? "Your inquiry {$no} received final approval, subject to requirements. IGP will contact you about the Request Letter and any other requirements. Your reservation is confirmed only after these are completed and verified."
                : "Outsider inquiry {$no} received final approval, subject to requirements. Send the client the Request Letter submission instructions and other requirements.",
            'outsider_requirements_sent' => "Request Letter requirements for your reservation {$no}: {$this->notes} Your reservation is confirmed once IGP verifies that they are complete.",
            'outsider_requirements_reported' => "IGP reports that the client completed the requirements for {$no}"
                . ($this->notes !== '' ? ": {$this->notes}" : '.') . ' The reservation can now be confirmed.',
            'outsider_reservation_confirmed' => $client
                ? "Your reservation {$no} is confirmed. The Request Letter and other requirements were completed and verified."
                : "Outsider reservation {$no} is confirmed; IGP verified the requirements.",
            default => null,
        };
    }

    private function buildConsolidatedMessage($notifiable = null): string
    {
        $message = '';
        $recipientType = $this->determineRecipientType($notifiable);

        $outsiderMessage = $this->outsiderInquiryMessage($recipientType);
        if ($outsiderMessage !== null) {
            return $outsiderMessage;
        }
        if (in_array($this->status, ['equipment_declined', 'equipment_issue_reported'], true)) {
            return $this->buildRoleAwareBody($notifiable);
        }

        if (in_array($this->status, ['venue_approved', 'equipment_approved'], true)) {
            $actorText = $this->approvalActorText();
            $statusLabel = $this->humanizeStatus($this->status);
            $message = $recipientType === 'requestor'
                ? "Your request status has been updated" . ($actorText !== '' ? " by {$actorText}" : '') . " to {$statusLabel}. Control No: {$this->facilityRequest->control_number}"
                : "This request status has been updated to {$statusLabel}. Control No: {$this->facilityRequest->control_number}";
        } elseif ($this->status === 'change_requested') {
            $message = "Request {$this->facilityRequest->control_number} was edited by {$this->actor} and returned to pending verification.";
        } elseif ($this->status === 'change_request_rejected') {
            $message = "The request change was rejected by " . ($this->actor ?: 'the reviewer') . ". The existing request approvals were preserved. Control No: {$this->facilityRequest->control_number}";
        } elseif ($this->status === 'approved') {
            if ($recipientType === 'requestor') {
                $message = 'Your request has been approved.';
            } elseif ($recipientType === 'venue_custodian') {
                $message = 'The facility portion of this request has been approved.';
            } elseif ($recipientType === 'equipment_custodian') {
                $message = 'The equipment portion of this request has been approved.';
            } else {
                $actors = [];

                if ($this->venueCustodian) {
                    $actors[] = $this->venueCustodian;
                }

                $actors = array_merge($actors, $this->equipmentCustodians);

                if ($this->supplyOffice) {
                    $actors[] = $this->supplyOffice;
                }

                if (empty($actors)) {
                    $message = 'Your request has been approved.';
                } elseif (count($actors) === 1) {
                    $message = "{$actors[0]} approves this request.";
                } else {
                    $lastActor = array_pop($actors);
                    $message = implode(', ', $actors) . ", and {$lastActor} approve this request.";
                }
            }

            $actorText = $this->approvalActorText();
            if ($recipientType === 'requestor' && $actorText !== '') {
                $message .= " Updated by {$actorText}.";
            }

            $message .= " Control No: {$this->facilityRequest->control_number}";
            if ($this->supplyOffice) {
                $message .= ' Your approved request is ready for pickup from the Supply Office.';
            }
        } elseif ($this->status === 'rejected') {
            $rejecter = $this->approvalActorText() ?: 'The system';
            $message = $recipientType === 'requestor'
                ? "Your request status has been updated by {$rejecter} to rejected. Control No: {$this->facilityRequest->control_number}"
                : "This request was rejected by {$rejecter}. Control No: {$this->facilityRequest->control_number}";
        } elseif ($this->status === 'needs_reschedule') {
            $admin = $this->supplyOffice ?? 'Supply Office';
            $reason = $this->conflictReason ?? 'scheduling conflict';
            $message = $recipientType === 'requestor'
                ? "Your request status has been updated by {$admin} to reschedule your reservation due to {$reason}. Control No: {$this->facilityRequest->control_number}"
                : "Supply Office asked that this reservation be rescheduled due to {$reason}. Control No: {$this->facilityRequest->control_number}";
        } elseif ($this->status === 'needs_revision') {
            $admin = $this->supplyOffice ?? 'Supply Office';
            $reason = $this->notes !== '' ? $this->notes : 'revision is required before final approval';
            $message = $recipientType === 'requestor'
                ? "Your request status has been updated by {$admin} to revise your reservation due to {$reason}. Control No: {$this->facilityRequest->control_number}"
                : "Supply Office asked that this reservation be revised due to {$reason}. Control No: {$this->facilityRequest->control_number}";
        } elseif ($this->status === 'equipment_returned') {
            $returnStatus = $this->facilityRequest->equipment_returned_status === 'fulfilled'
                ? 'All equipment has been accounted for and the return is complete.'
                : 'A partial equipment return has been recorded.';

            $returnedQty = (int) ($this->facilityRequest->equipment_returned_items ? array_sum(array_map(function ($custodianItems) {
                return array_sum((array) ($custodianItems['equipment'] ?? []));
            }, (array) $this->facilityRequest->equipment_returned_items)) : 0);
            $damagedQty = (int) ($this->facilityRequest->equipment_return_damaged_quantity ?? 0);
            $missingQty = (int) ($this->facilityRequest->equipment_return_missing_quantity ?? 0);

            $message = $returnStatus . " Returned: {$returnedQty}; Damaged: {$damagedQty}; Missing: {$missingQty}. Control No: {$this->facilityRequest->control_number}";
            if ($damagedQty > 0 || $missingQty > 0) {
                $message .= ' Additional review may be required.';
            }
        } else {
            $message = 'Your request status has been updated to ' . $this->humanizeStatus($this->status) . ". Control No: {$this->facilityRequest->control_number}";
        }

        return $message;
    }

    private function getRequestRouteFor($notifiable): string
    {
        $requestId = $this->facilityRequest->id;

        // Handle unsaved requests gracefully by returning home URL
        if (! $requestId) {
            return route('home');
        }

        if (! $notifiable) {
            return route('request.show', ['id' => $requestId]);
        }

        if ($notifiable->id === $this->facilityRequest->requested_by_id) {
            return route('request.show', ['id' => $requestId]);
        }

        if (($notifiable->isAdmin() || $notifiable->isCustodian()) && $notifiable->can('view', $this->facilityRequest)) {
            return route('request.show', ['id' => $requestId]);
        }

        return route('request.show', ['id' => $requestId]);
    }

    private function determineRecipientType($notifiable): string
    {
        if (! $notifiable) {
            return 'requestor';
        }

        if ($notifiable->id === $this->facilityRequest->requested_by_id) {
            return 'requestor';
        }

        if ($notifiable->isCustodianVenue()) {
            return 'venue_custodian';
        }

        if ($notifiable->isCustodianEquipment()) {
            return 'equipment_custodian';
        }

        return 'admin';
    }

    public function toBroadcast($notifiable): BroadcastMessage
    {
        return new BroadcastMessage([
            'request_id' => $this->facilityRequest->id,
            'control_number' => $this->facilityRequest->control_number,
            'activity' => $this->facilityRequest->name_of_activity,
            'requestor_name' => $this->facilityRequest->requester?->name ?? 'Unknown requestor',
            'status' => $this->status,
            'title' => $this->notificationTitle(),
            'body' => $this->buildRoleAwareBody($notifiable),
            'message' => $this->buildConsolidatedMessage($notifiable),
            'route' => $this->getRequestRouteFor($notifiable),
            'notes' => $this->notes,
            'actors' => [
                'venue_custodian' => $this->venueCustodian,
                'equipment_custodians' => $this->equipmentCustodians,
                'supply_office' => $this->supplyOffice,
            ],
            'updated_at' => now()->toDateTimeString(),
        ]);
    }

    public function toMail($notifiable): MailMessage
    {
        $statusLabel = match($this->status) {
            'approved'          => '✅ Request Approved',
            'rejected'          => '❌ Request Rejected',
            'needs_reschedule'  => '🔄 Rescheduling Required',
            'needs_revision'    => '📝 Needs Revision',
            'equipment_returned'=> '🔄 Equipment Returned',
            'request_cancelled' => '❌ Request Cancelled',
            'venue_approved'    => '✅ Facility Approved',
            'equipment_approved'=> '✅ Equipment Approved',
            'change_requested' => '📝 Request Edited — Verification Required',
            'change_request_rejected' => '❌ Change Request Rejected',
            'request_submitted' => '📨 Reservation Submitted',
            default             => '📣 ' . $this->humanizeStatus($this->status),
        };

        $mail = (new MailMessage)
            ->subject("{$statusLabel} — {$this->facilityRequest->control_number}")
            ->greeting("Hello {$notifiable->name}!")
            ->line($this->buildConsolidatedMessage($notifiable))
            ->line("**Activity:** {$this->facilityRequest->name_of_activity}")
            ->line("**Control No:** {$this->facilityRequest->control_number}")
            ->line("**Date:** {$this->facilityRequest->formatDateForDisplay($this->facilityRequest->start_date)}")
            ->line("**Time:** {$this->facilityRequest->formatTimeForDisplay($this->facilityRequest->start_time)}" . ($this->facilityRequest->end_time ? ' - ' . $this->facilityRequest->formatTimeForDisplay($this->facilityRequest->end_time) : ''))
            ->line("**Facility:** " . implode(', ', $this->facilityRequest->getVenueNames()))
            ->action('View Request', $this->getRequestRouteFor($notifiable));

        if ($this->notes) {
            $mail->line("**Notes:** {$this->notes}");
        }

        return $mail;
    }

    public function toArray($notifiable): array
    {
        return [
            'request_id'     => $this->facilityRequest->id,
            'control_number' => $this->facilityRequest->control_number,
            'activity'       => $this->facilityRequest->name_of_activity,
            'requestor_name' => $this->facilityRequest->requester?->name ?? 'Unknown requestor',
            'status'         => $this->status,
            'title'          => $this->notificationTitle(),
            'body'           => $this->buildRoleAwareBody($notifiable),
            'message'        => $this->buildConsolidatedMessage($notifiable),
            'route'          => $this->getRequestRouteFor($notifiable),
            'notes'          => $this->notes,
            'actors' => [
                'venue_custodian' => $this->venueCustodian,
                'equipment_custodians' => $this->equipmentCustodians,
                'supply_office' => $this->supplyOffice,
            ],
            'return_status' => $this->facilityRequest->equipment_returned_status,
            'damaged_quantity' => (int) ($this->facilityRequest->equipment_return_damaged_quantity ?? 0),
            'missing_quantity' => (int) ($this->facilityRequest->equipment_return_missing_quantity ?? 0),
        ];
    }
}