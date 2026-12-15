<?php

namespace Tests\Feature;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\NewFacilityRequestNotification;
use App\Notifications\RequestStatusChanged;
use App\Services\AvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * B / DEC15-001 §3, §5: Submitted (IGP intake) → Facility Custodian → Supply Office availability
 * verification → Final Approval by the PIT Supply Office Admin (subject to requirements) →
 * IGP Coordination (Request Letter, optional schedule hold) → Confirmed by IGP once the
 * requirements are completed and verified. IGP never approves or rejects.
 */
class OutsiderInquiryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $outsider;

    private User $igp;

    private User $custodian;

    private User $supplyOffice;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->date = now()->addDays(10)->toDateString();
        $this->outsider = User::factory()->create([
            'role' => 'requestor',
            'requestor_type' => 'outsider',
            'name' => 'Rosa Client',
            'contact_number' => '09170000000',
            'office_or_organization' => 'Leyte Events Co.',
            'verification_status' => 'verified',
        ]);
        $this->igp = User::factory()->create(['role' => 'igp', 'name' => 'Ina IGP']);
        $this->custodian = User::factory()->create(['role' => 'custodian-venue', 'name' => 'Gym Custodian']);
        $this->supplyOffice = User::factory()->create(['role' => 'admin', 'username' => config('pitfr.final_approver_username')]);
        Venue::create(['name' => 'Covered Court', 'capacity' => 500, 'custodian_id' => $this->custodian->id, 'is_active' => true]);
    }

    private function submitInquiry(array $overrides = []): FacilityRequest
    {
        $this->actingAs($this->outsider)->post(route('requestor.store'), array_merge([
            'department' => 'Leyte Events Co.',
            'organization_name' => 'Leyte Events Co.',
            'name_of_activity' => 'Company Anniversary',
            'purpose' => 'Annual gathering',
            'expected_participants' => 120,
            'venue' => ['Covered Court'],
            'venue_schedules' => ['Covered Court' => [
                'start_date' => $this->date, 'end_date' => $this->date,
                'start_time' => '13:00', 'end_time' => '17:00',
                'reservation_duration' => 'specific_time',
            ]],
            'contact_person' => 'Rosa Client',
            'contact_number' => '09171112222',
            'contact_email' => 'rosa@example.test',
            'additional_remarks' => 'We will bring our own sound system.',
            'e_signature_file' => UploadedFile::fake()->create('signature.png', 50, 'image/png'),
            // DEC16-01: outsiders submit the required Request Letter.
            'request_letter_file' => UploadedFile::fake()->create('request-letter.pdf', 100, 'application/pdf'),
        ], $overrides))->assertSessionHasNoErrors();

        return FacilityRequest::query()->where('requested_by_id', $this->outsider->id)->latest('id')->firstOrFail();
    }

    /** Custodian endorsement, availability verification and the Admin's Final Approval. */
    private function finalApprove(FacilityRequest $inquiry): void
    {
        $this->actingAs($this->custodian)->post(route('custodian.update'), ['id' => $inquiry->id, 'action' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($this->supplyOffice)->post(route('supply-office.requests.availability-review'), [
            'id' => $inquiry->id,
            'decision' => 'available',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->supplyOffice)->post(route('request.supply.final-approval', $inquiry))->assertSessionHasNoErrors();
    }

    /** Final Approval, then IGP sends the Request Letter instructions with an optional hold. */
    private function approveAndCoordinate(FacilityRequest $inquiry, ?string $holdUntil = null): void
    {
        $this->finalApprove($inquiry);
        $this->actingAs($this->igp)->post(route('igp.coordinate', $inquiry), array_filter([
            'igp_coordination_notes' => 'Submit the signed Request Letter to the IGP Office.',
            'outsider_hold_until' => $holdUntil,
        ]))->assertSessionHasNoErrors();
    }

    public function test_full_workflow_from_inquiry_to_confirmed_reservation(): void
    {
        // 1. Outsider submits: the inquiry waits for IGP; custodians do not see it yet.
        $inquiry = $this->submitInquiry();
        $this->assertSame('submitted', $inquiry->outsider_stage);
        $this->assertSame('rosa@example.test', $inquiry->contact_email);
        $this->assertSame('We will bring our own sound system.', $inquiry->additional_remarks);
        Notification::assertSentTo($this->igp, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_submitted');

        $this->actingAs($this->custodian)->get(route('request.show', $inquiry->id))->assertForbidden();
        $this->actingAs($this->custodian)->get(route('custodian.index'))->assertOk()->assertDontSee($inquiry->control_number);
        $this->actingAs($this->custodian)->post(route('custodian.update'), ['id' => $inquiry->id, 'action' => 'approve'])
            ->assertSessionHasErrors('action');

        // 2. IGP opens and forwards it; the venue custodian is notified.
        $this->actingAs($this->igp)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertSee('Forward to facility custodian')
            ->assertSee('09171112222');
        $this->assertSame('igp_review', $inquiry->fresh()->outsider_stage);
        $this->actingAs($this->igp)->post(route('igp.forward', $inquiry), ['igp_review_notes' => 'Details complete.'])->assertSessionHasNoErrors();
        $this->assertSame('custodian_review', $inquiry->fresh()->outsider_stage);
        Notification::assertSentTo($this->custodian, NewFacilityRequestNotification::class);
        Notification::assertSentTo($this->outsider, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_forwarded');

        // 3. Custodian endorses; the Supply Office is notified.
        $this->actingAs($this->custodian)->get(route('custodian.index'))->assertOk()->assertSee($inquiry->control_number);
        $this->actingAs($this->custodian)->post(route('custodian.update'), ['id' => $inquiry->id, 'action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('endorsed', $inquiry->fresh()->outsider_stage);
        Notification::assertSentTo($this->supplyOffice, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_endorsed');

        // 4. Supply Office staff verify availability only: no approval, no hold.
        $this->actingAs($this->supplyOffice)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertDontSee('name="outsider_hold_until"', false);
        $this->actingAs($this->supplyOffice)->post(route('supply-office.requests.availability-review'), [
            'id' => $inquiry->id,
            'decision' => 'available',
            'outsider_hold_until' => now()->addDays(5)->toDateString(), // ignored: IGP sets holds
        ])->assertSessionHasNoErrors();
        $inquiry->refresh();
        $this->assertSame('availability_verified', $inquiry->outsider_stage);
        $this->assertSame('pending', $inquiry->status);
        $this->assertNull($inquiry->outsider_hold_until);
        Notification::assertSentTo($this->outsider, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_availability_verified');
        Notification::assertNotSentTo($this->igp, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_approved');

        // IGP cannot coordinate before the Final Approval, nor grant it.
        $this->actingAs($this->igp)->post(route('igp.coordinate', $inquiry), ['igp_coordination_notes' => 'Too early.'])->assertStatus(409);
        $this->actingAs($this->igp)->post(route('request.supply.final-approval', $inquiry));
        $this->assertSame('availability_verified', $inquiry->fresh()->outsider_stage);
        $this->assertNull($inquiry->fresh()->approved_by_id);

        // 5. Final Approval by the PIT Supply Office Admin, subject to requirements (not Confirmed).
        $this->actingAs($this->supplyOffice)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertSee('Grant Final Approval (Subject to Requirements)');
        $this->actingAs($this->supplyOffice)->post(route('request.supply.final-approval', $inquiry))->assertSessionHasNoErrors();
        $inquiry->refresh();
        $this->assertSame('approved', $inquiry->outsider_stage);
        $this->assertSame('pending', $inquiry->status, 'Final Approval must not confirm the reservation.');
        $this->assertSame($this->supplyOffice->id, (int) $inquiry->approved_by_id);
        Notification::assertSentTo($this->igp, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_approved');
        Notification::assertSentTo($this->outsider, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_approved');

        // 6. IGP sends the Request Letter instructions and holds the schedule.
        $this->actingAs($this->igp)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertSee('Request Letter Submission Instructions')
            ->assertSee('Hold the schedule until (optional requirements deadline)')
            ->assertSee('While held, internal requests cannot book this facility and time. Leave blank for no hold.');
        $this->actingAs($this->igp)->post(route('igp.coordinate', $inquiry), [
            'igp_coordination_notes' => 'Submit the signed Request Letter to the IGP Office by Friday.',
            'outsider_hold_until' => now()->addDays(5)->toDateString(),
        ])->assertSessionHasNoErrors();
        $inquiry->refresh();
        $this->assertSame('igp_coordination', $inquiry->outsider_stage);
        $this->assertTrue($inquiry->hasActiveOutsiderHold());
        Notification::assertSentTo($this->outsider, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_requirements_sent');

        // IGP may change the hold, but not past the reservation date.
        $this->actingAs($this->igp)->post(route('igp.hold', $inquiry), ['outsider_hold_until' => now()->addDays(20)->toDateString()])
            ->assertSessionHasErrors('outsider_hold_until');
        $this->actingAs($this->igp)->post(route('igp.hold', $inquiry), ['outsider_hold_until' => now()->addDays(6)->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertSame(now()->addDays(6)->toDateString(), $inquiry->fresh()->outsider_hold_until->toDateString());

        // 7. IGP records the requirements as completed and verified: Confirmed.
        $this->actingAs($this->igp)->post(route('igp.requirements', $inquiry), ['notes' => 'Signed Request Letter received and verified.'])->assertSessionHasNoErrors();
        $inquiry->refresh();
        $this->assertSame('approved', $inquiry->status);
        $this->assertSame('confirmed', $inquiry->outsider_stage);
        $this->assertNull($inquiry->outsider_hold_until);
        Notification::assertSentTo($this->outsider, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_reservation_confirmed');

        // History records every important step.
        foreach (['outsider_inquiry_submitted', 'igp_review_started', 'igp_forwarded_to_custodian', 'outsider_inquiry_endorsed', 'outsider_availability_verified', 'final_approved', 'igp_coordination_started', 'outsider_hold_updated', 'outsider_reservation_confirmed'] as $action) {
            $this->assertDatabaseHas('request_histories', ['facility_request_id' => $inquiry->id, 'action' => $action]);
        }
    }

    public function test_legacy_inquiry_in_coordination_still_ends_with_supply_office_final_approval(): void
    {
        $inquiry = $this->submitInquiry();
        $inquiry->update(['outsider_stage' => 'igp_coordination', 'venue_status' => 'approved', 'supply_office_review_status' => 'confirmed', 'equipment_status' => 'approved']);

        $this->actingAs($this->igp)->post(route('igp.requirements', $inquiry), ['notes' => 'Request Letter received.'])->assertSessionHasNoErrors();
        $this->assertSame('pending', $inquiry->fresh()->status, 'IGP cannot confirm an inquiry the Admin has not approved.');
        Notification::assertSentTo($this->supplyOffice, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_requirements_reported');

        $this->actingAs($this->supplyOffice)->post(route('request.supply.final-approval', $inquiry))->assertSessionHasNoErrors();
        $this->assertSame('approved', $inquiry->fresh()->status);
    }

    public function test_confirmed_outsider_reservation_blocks_internal_bookings(): void
    {
        $inquiry = $this->submitInquiry();
        $inquiry->update(['outsider_stage' => 'igp_coordination', 'status' => 'approved', 'venue_status' => 'approved', 'supply_office_review_status' => 'confirmed', 'equipment_status' => 'approved']);

        $result = app(AvailabilityService::class)->checkVenueAvailability('Covered Court', Carbon::parse($this->date . ' 14:00'), Carbon::parse($this->date . ' 15:00'));
        $this->assertFalse($result['available']);
    }

    public function test_hold_blocks_internal_bookings_until_the_deadline_and_cancelling_releases_it(): void
    {
        $inquiry = $this->submitInquiry();
        $this->actingAs($this->igp)->post(route('igp.forward', $inquiry))->assertSessionHasNoErrors();
        $this->approveAndCoordinate($inquiry, now()->addDays(3)->toDateString());

        $slot = [Carbon::parse($this->date . ' 14:00'), Carbon::parse($this->date . ' 15:00')];
        $this->assertFalse(app(AvailabilityService::class)->checkVenueAvailability('Covered Court', ...$slot)['available'], 'Held schedule must block internal requests.');

        // After the deadline the hold lapses on its own.
        $this->travelTo(now()->addDays(4));
        $this->assertTrue(app(AvailabilityService::class)->checkVenueAvailability('Covered Court', ...$slot)['available']);
        $this->travelBack();

        // The Supply Office can cancel the approval, which releases the schedule.
        $this->actingAs($this->supplyOffice)->post(route('supply-office.outsider.cancel-approval', $inquiry), ['reason' => 'Requirements not completed by the deadline.'])
            ->assertSessionHasNoErrors();
        $inquiry->refresh();
        $this->assertSame('cancelled', $inquiry->outsider_stage);
        $this->assertNull($inquiry->outsider_hold_until);
        Notification::assertSentTo($this->igp, RequestStatusChanged::class, fn ($n) => $n->status === 'request_cancelled');
    }

    public function test_approval_without_deadline_does_not_hold_the_schedule(): void
    {
        $inquiry = $this->submitInquiry();
        $this->actingAs($this->igp)->post(route('igp.forward', $inquiry))->assertSessionHasNoErrors();
        $this->approveAndCoordinate($inquiry);

        $this->assertSame('pending', $inquiry->fresh()->status);
        $this->assertFalse($inquiry->fresh()->hasActiveOutsiderHold());
        $this->assertTrue(app(AvailabilityService::class)->checkVenueAvailability('Covered Court', Carbon::parse($this->date . ' 14:00'), Carbon::parse($this->date . ' 15:00'))['available']);
    }

    public function test_custodian_non_endorsement_goes_to_the_supply_office(): void
    {
        $inquiry = $this->submitInquiry();
        $this->actingAs($this->igp)->post(route('igp.forward', $inquiry))->assertSessionHasNoErrors();

        $this->actingAs($this->custodian)->post(route('custodian.update'), [
            'id' => $inquiry->id, 'action' => 'reject', 'notes' => 'Gym floor maintenance that week.',
        ])->assertSessionHasNoErrors();

        $inquiry->refresh();
        $this->assertSame('not_endorsed', $inquiry->outsider_stage);
        $this->assertSame('pending', $inquiry->status, 'The custodian cannot reject; the Supply Office decides.');
        Notification::assertSentTo($this->supplyOffice, RequestStatusChanged::class, fn ($n) => $n->status === 'outsider_inquiry_not_endorsed');
    }

    public function test_final_approval_alone_does_not_hold_the_schedule(): void
    {
        $inquiry = $this->submitInquiry();
        $this->actingAs($this->igp)->post(route('igp.forward', $inquiry))->assertSessionHasNoErrors();
        $this->finalApprove($inquiry);

        $this->assertSame('approved', $inquiry->fresh()->outsider_stage);
        $this->assertFalse($inquiry->fresh()->hasActiveOutsiderHold());
    }

    public function test_igp_cannot_approve_reject_or_see_internal_requests(): void
    {
        $inquiry = $this->submitInquiry();
        $internal = FacilityRequest::factory()->create(['requested_by_id' => User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty'])->id]);

        $this->actingAs($this->igp)->post(route('supply-office.update'), ['id' => $inquiry->id, 'action' => 'approve'])->assertForbidden();
        $this->actingAs($this->igp)->post(route('custodian.update'), ['id' => $inquiry->id, 'action' => 'approve'])->assertForbidden();
        $this->actingAs($this->igp)->get(route('request.show', $internal->id))->assertForbidden();
        $this->actingAs($this->igp)->get(route('supply-office.index'))->assertForbidden();
    }

    public function test_outsider_sees_only_their_own_inquiries_and_cannot_use_igp_actions(): void
    {
        $inquiry = $this->submitInquiry();
        $other = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);

        $this->actingAs($other)->get(route('request.show', $inquiry->id))->assertForbidden();
        $this->actingAs($this->outsider)->post(route('igp.forward', $inquiry))->assertForbidden();
        $this->actingAs($this->outsider)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertSee('Outsider reservation inquiry')
            ->assertSee('Submitted');
    }

    public function test_outsider_document_has_no_draft_or_final_copy_classification(): void
    {
        // DEC15-001 §4: the form does not ask, nothing is classified and no deadline is set.
        $this->actingAs($this->outsider)->get(route('requestor.index', ['tab' => 'create']))->assertOk()
            ->assertDontSee('name="proposal_submission_type"', false)
            ->assertDontSee('Is this the final copy?');

        $inquiry = $this->submitInquiry(['proposal_submission_type' => null]);
        // DEC16-01: the outsider's document is the Request Letter (no Activity Proposal).
        $this->assertNotNull($inquiry->request_letter_file);
        $this->assertNull($inquiry->activity_proposal_file);
        $this->assertNull($inquiry->proposal_deadline);
        $this->assertSame(0, \App\Models\ActivityProposalVersion::query()->where('facility_request_id', $inquiry->id)->count());

        $this->actingAs($this->outsider)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertDontSee('Draft / Preliminary Copy')
            ->assertDontSee('name="submission_type"', false);
        $this->actingAs($this->supplyOffice)->get(route('request.show', $inquiry->id))->assertOk()
            ->assertDontSee('Verify Final Copy');
    }

    public function test_internal_requestor_still_classifies_draft_or_final_copy(): void
    {
        $faculty = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty']);
        $this->actingAs($faculty)->get(route('requestor.index', ['tab' => 'create']))->assertOk()
            ->assertSee('name="proposal_submission_type"', false);
    }

    public function test_internal_requests_are_unaffected(): void
    {
        $faculty = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty']);
        $this->actingAs($faculty)->post(route('requestor.store'), [
            'department' => 'IT',
            'name_of_activity' => 'Faculty Seminar',
            'expected_participants' => 30,
            'venue' => ['Covered Court'],
            'venue_schedules' => ['Covered Court' => ['start_date' => $this->date, 'end_date' => $this->date, 'start_time' => '08:00', 'end_time' => '10:00', 'reservation_duration' => 'specific_time']],
            'e_signature_file' => UploadedFile::fake()->create('signature.png', 50, 'image/png'),
            'activity_proposal_file' => UploadedFile::fake()->create('proposal.pdf', 50, 'application/pdf'),
            'proposal_submission_type' => 'final',
        ]);

        $request = FacilityRequest::query()->where('requested_by_id', $faculty->id)->first();
        $this->assertNotNull($request);
        $this->assertNull($request->outsider_stage);
        $this->actingAs($this->custodian)->get(route('custodian.index'))->assertOk()->assertSee($request->control_number);
        Notification::assertNotSentTo($this->igp, RequestStatusChanged::class);
    }

    // ---- DEC16-01: Section V. Documents of the Outsider Request Form ----

    public function test_outsider_form_asks_only_for_the_required_request_letter(): void
    {
        $html = $this->actingAs($this->outsider)->get(route('requestor.index', ['tab' => 'create']))->assertOk()->getContent();

        $this->assertStringContainsString('<input id="request_letter_file" name="request_letter_file"', $html);
        $this->assertStringContainsString('Upload an official request letter addressed to the appropriate PIT authority, stating the purpose of the activity, requested facility, proposed schedule, and other relevant details.', $html);
        $this->assertMatchesRegularExpression('/Request Letter <span class="required-asterisk">\*<\/span>/', $html);
        $this->assertStringNotContainsString('<input id="activity_proposal_file"', $html);
        $this->assertStringNotContainsString('<input id="igp_receipt_file"', $html);
        $this->assertStringNotContainsString('Receipt document', $html);
        // Submission checklist
        $this->assertStringContainsString('All required fields are completed.', $html);
        $this->assertStringContainsString('Facility, schedule, and equipment details are complete.', $html);
        $this->assertStringContainsString('Required Request Letter is uploaded.', $html);
    }

    public function test_an_outsider_cannot_submit_without_a_request_letter(): void
    {
        $this->actingAs($this->outsider)->post(route('requestor.store'), $this->inquiryData())
            ->assertSessionHasErrors(['request_letter_file' => 'Please upload your Request Letter before submitting.']);
        $this->assertSame(0, FacilityRequest::query()->where('requested_by_id', $this->outsider->id)->count());
    }

    public function test_the_request_letter_must_be_a_pdf_jpeg_or_png_up_to_10mb(): void
    {
        $this->actingAs($this->outsider)->post(route('requestor.store'), $this->inquiryData([
            'request_letter_file' => UploadedFile::fake()->create('letter.docx', 100, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ]))->assertSessionHasErrors('request_letter_file');
        $this->actingAs($this->outsider)->post(route('requestor.store'), $this->inquiryData([
            'request_letter_file' => UploadedFile::fake()->create('letter.pdf', 10241, 'application/pdf'),
        ]))->assertSessionHasErrors('request_letter_file');
        $this->assertSame(0, FacilityRequest::query()->where('requested_by_id', $this->outsider->id)->count());

        $inquiry = $this->submitInquiry(['request_letter_file' => UploadedFile::fake()->create('letter.png', 200, 'image/png')]);
        $this->assertStringEndsWith('.png', $inquiry->request_letter_file);
    }

    public function test_the_request_letter_is_saved_and_available_to_igp_and_the_supply_office(): void
    {
        $inquiry = $this->submitInquiry([
            // Obsolete outsider documents are no longer accepted.
            'activity_proposal_file' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
            'igp_receipt_file' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
        ]);

        $this->assertNotNull($inquiry->request_letter_file);
        $this->assertNull($inquiry->activity_proposal_file);
        $this->assertNull($inquiry->igp_receipt_file);
        $this->assertSame('request-letter.pdf', data_get($inquiry->document_metadata, 'request_letter.original_name'));
        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('local')->exists('documents/request_letter/' . $inquiry->request_letter_file));
        $this->assertSame('awaiting_availability', $inquiry->igp_payment_status, 'No payment is asked at submission.');

        foreach ([$this->igp, $this->supplyOffice, $this->outsider] as $viewer) {
            $this->actingAs($viewer)->get(route('request.show', $inquiry->id))->assertOk()
                ->assertSee('Request Letter')->assertSee('Download Request Letter');
            $this->actingAs($viewer)->get(route('request.proposal.download', ['id' => $inquiry->id, 'document' => 'request_letter']))->assertOk();
        }
        $this->actingAs($this->supplyOffice)->get(route('request.proposal', ['id' => $inquiry->id, 'document' => 'request_letter']))->assertOk();

        $other = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);
        $this->actingAs($other)->get(route('request.proposal.download', ['id' => $inquiry->id, 'document' => 'request_letter']))->assertForbidden();

        \Illuminate\Support\Facades\Storage::disk('local')->delete('documents/request_letter/' . $inquiry->request_letter_file);
    }

    public function test_editing_keeps_the_request_letter_unless_replaced(): void
    {
        $inquiry = $this->submitInquiry();
        $letter = $inquiry->request_letter_file;

        $this->actingAs($this->outsider)->put(route('requestor.update', $inquiry->id), $this->inquiryData(['purpose' => 'Updated purpose']))
            ->assertSessionHasNoErrors();
        $this->assertSame($letter, $inquiry->fresh()->request_letter_file);
        $this->assertSame('Updated purpose', $inquiry->fresh()->purpose);

        \Illuminate\Support\Facades\Storage::disk('local')->delete('documents/request_letter/' . $letter);
    }

    public function test_internal_requestors_keep_their_document_requirements(): void
    {
        $faculty = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty']);
        $html = $this->actingAs($faculty)->get(route('requestor.index', ['tab' => 'create']))->assertOk()->getContent();

        $this->assertStringContainsString('<input id="activity_proposal_file"', $html);
        $this->assertStringNotContainsString('<input id="request_letter_file"', $html);
        $this->assertStringContainsString('Supporting documents uploaded', $html);
    }

    private function inquiryData(array $overrides = []): array
    {
        return array_merge([
            'organization_name' => 'Leyte Events Co.',
            'name_of_activity' => 'Company Anniversary',
            'purpose' => 'Annual gathering',
            'expected_participants' => 120,
            'venue' => ['Covered Court'],
            'venue_schedules' => ['Covered Court' => [
                'start_date' => $this->date, 'end_date' => $this->date,
                'start_time' => '13:00', 'end_time' => '17:00',
                'reservation_duration' => 'specific_time',
            ]],
            'contact_person' => 'Rosa Client',
            'contact_number' => '09171112222',
            'contact_email' => 'rosa@example.test',
        ], $overrides);
    }
}
