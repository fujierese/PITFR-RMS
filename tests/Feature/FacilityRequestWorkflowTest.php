<?php

namespace Tests\Feature;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Equipment;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FacilityRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    public function test_emergency_request_can_be_submitted_even_when_venue_conflicts_exist()
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        $equipmentCustodian = User::factory()->create(['role' => 'custodian-equipment']);
        $this->travelTo(now()->setTime(8, 0));
        $startDate = now()->toDateString();

        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $venueCustodian->id,
        ]);
        Equipment::factory()->create([
            'name' => 'Sound System',
            'custodian_id' => $equipmentCustodian->id,
            'quantity' => 5,
            'quantity_available' => 5,
        ]);

        $conflictingRequest = FacilityRequest::create([
            'control_number' => 'TEST-CONFLICT-001',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Existing Seminar',
            'expected_participants' => 50,
            'start_date' => $startDate,
            'end_date' => $startDate,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
            'is_emergency' => false,
        ]);
        $conflictingRequest->syncRelationalItems();

        $response = $this->actingAs($requester)
            ->post(route('requestor.store'), [
                'department' => 'IT Department',
                'name_of_activity' => 'Urgent Seminar',
                'expected_participants' => 50,
                'start_date' => $startDate,
                'end_date' => $startDate,
                'start_time' => '10:00',
                'end_time' => '12:00',
                'venue' => 'Conference Hall & Interaction Center (CHIC)',
                'equipment' => ['Sound System'],
                'equipment_quantities' => ['Sound System' => 1],
                'emergency_justification' => 'Need immediate review',
                'is_emergency' => true,
                'activity_proposal_file' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
                'proposal_submission_type' => 'final',
                'e_signature_file' => UploadedFile::fake()->create('signature.png', 100, 'image/png'),
            ]);

        $response->assertRedirect(route('requestor.index', ['tab' => 'requests']));
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('facility_requests', [
            'name_of_activity' => 'Urgent Seminar',
            'is_emergency' => true,
            'priority' => 'institutional',
            'requested_priority' => 'institutional',
        ]);
    }

    public function test_custodian_verification_uses_current_schema_without_old_approval_columns()
    {
        Notification::fake();
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);

        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $venueCustodian->id,
        ]);

        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-APPROVAL-001',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Seminar',
            'expected_participants' => 50,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $response = $this->actingAs($venueCustodian)
            ->post(route('request.custodian.verify', $facilityRequest), ['notes' => 'Verified']);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $facilityRequest->refresh();

        $this->assertSame('approved', $facilityRequest->venue_status);
        $this->assertDatabaseHas('request_histories', [
            'facility_request_id' => $facilityRequest->id,
            'action' => 'custodian_endorsed',
            'user_id' => $venueCustodian->id,
        ]);
        Notification::assertSentTo($requester, \App\Notifications\RequestStatusChanged::class, function ($notification): bool {
            return $notification->status === 'venue_approved';
        });
    }

    public function test_custodian_assigned_to_venue_and_equipment_can_confirm_each_workflow_stage(): void
    {
        Notification::fake();
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $custodian = User::factory()->create(['role' => 'custodian']);
        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $custodian->id,
        ]);
        Equipment::create([
            'name' => 'Sound System',
            'custodian_id' => $custodian->id,
            'quantity' => 2,
            'quantity_available' => 2,
        ]);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-DUAL-CUSTODIAN-STAGES',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Dual Custodian Workflow',
            'expected_participants' => 20,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $this->assertTrue($custodian->isCustodianVenue());
        $this->assertTrue($custodian->isCustodianEquipment());

        $this->actingAs($custodian)
            ->post(route('request.custodian.verify', $facilityRequest), ['notes' => 'Venue is available'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Facility availability confirmed. The request is now waiting for Supply Office confirmation.')
            ->assertSessionHasNoErrors();

        $facilityRequest->refresh();
        $this->assertSame('approved', $facilityRequest->venue_status);
        $this->assertSame('pending', $facilityRequest->equipment_status);

        $facilityRequest->update(['supply_office_review_status' => 'confirmed']);
        $this->actingAs($custodian)
            ->get(route('request.show', $facilityRequest))
            ->assertOk()
            ->assertSee('Approve Assigned Equipment');

        $this->actingAs($custodian)
            ->post(route('request.custodian.verify', $facilityRequest), ['notes' => 'Equipment is available'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $facilityRequest->refresh();
        $this->assertSame('approved', $facilityRequest->venue_status);
        $this->assertSame('approved', $facilityRequest->equipment_status);
        $this->assertSame('approved', $facilityRequest->getCustodianEquipmentStatus((int) $custodian->id));
    }

    public function test_custodian_rejection_notifies_the_requestor(): void
    {
        Notification::fake();
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $venueCustodian->id,
        ]);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-REJECTION-NOTIFICATION',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Rejection Notification Test',
            'expected_participants' => 20,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);
        $facilityRequest->syncRelationalItems();

        $this->actingAs($venueCustodian)
            ->post(route('request.custodian.reject', $facilityRequest), ['notes' => 'Venue unavailable'])
            ->assertRedirect();

        $facilityRequest->refresh();
        $this->assertSame('pending', $facilityRequest->status);
        $this->assertSame('needs_reschedule', $facilityRequest->venue_status);
        Notification::assertSentTo($requester, \App\Notifications\RequestStatusChanged::class, function ($notification): bool {
            return $notification->status === 'venue_availability_unavailable';
        });
    }

    public function test_request_details_uses_independent_workflow_icons(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-WORKFLOW-ICONS',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Workflow Icon Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Gymnasium'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'priority' => 'regular',
        ]);

        $response = $this->withViewErrors([])
            ->actingAs($requester)
            ->get(route('request.show', $facilityRequest));

        $response->assertOk();
        $response->assertSee('aria-label="approved"', false);
        $response->assertSee('aria-label="pending"', false);
        $response->assertSee('✓', false);
        $response->assertSee('🕐', false);
        $response->assertDontSee('>Completed</span>', false);
        $response->assertDontSee('>Current</span>', false);
        // FIX-01-DEC: "Upcoming" now appears only as the separate Event Status, not as a workflow step.
        $response->assertSee('data-status-card="event"', false);
        $response->assertDontSee('data-step="lifecycle"', false);
    }

    public function test_request_details_separates_venue_included_equipment_from_additional_requests(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-EQUIPMENT-SECTIONS',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Equipment Section Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Balay Alumni'],
            'equipment' => ['Sound System', 'Aircon', 'Chairs', 'Tables'],
            'equipment_quantities' => [
                'Sound System' => 1,
                'Aircon' => 1,
                'Chairs' => 1,
                'Tables' => 2,
            ],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'priority' => 'regular',
        ]);

        $response = $this->actingAs($requester)
            ->get(route('request.show', $facilityRequest));

        $response->assertOk()
            ->assertSee('Reservation Details')
            ->assertSee('Requestor Information')
            ->assertDontSee('Request Summary')
            ->assertDontSee('Activity Details')
            ->assertSee('3 included')
            ->assertSee('1 additional');

        $html = $response->getContent();
        $equipmentStart = strrpos(substr($html, 0, strpos($html, 'Provided with facility')), 'Equipment');
        $proposalStart = strpos($html, 'Proposal', $equipmentStart);
        $equipmentSection = substr($html, $equipmentStart, $proposalStart - $equipmentStart);

        $this->assertSame(1, substr_count($equipmentSection, 'Sound System'));
        $this->assertSame(1, substr_count($equipmentSection, 'Aircon'));
        $this->assertSame(1, substr_count($equipmentSection, 'Chairs'));
        $this->assertSame(1, substr_count($equipmentSection, 'Tables'));
    }

    public function test_request_details_shows_venue_confirmation_before_supply_office_and_skips_unneeded_equipment_review(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-WORKFLOW-AVAILABILITY-FIRST',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Venue Included Equipment Workflow Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Sound System', 'Iwata Cooler Fans', 'Podium', 'HDMI', 'Television (CHIC)'],
            'equipment_quantities' => [
                'Sound System' => 1,
                'Iwata Cooler Fans' => 1,
                'Podium' => 1,
                'HDMI' => 1,
                'Television (CHIC)' => 1,
            ],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $response = $this->actingAs($requester)
            ->get(route('request.show', $facilityRequest));

        $response->assertOk()
            ->assertSee('Current stage: Facility Availability Confirmation')
            ->assertSee('Reservation Approval')
            ->assertDontSee('Current Workflow Stage')
            ->assertDontSee('>Equipment Review</p>', false);

        $html = $response->getContent();
        $supplyReviewPosition = strpos($html, '>Supply Office Availability Confirmation</p>');
        $venueReviewPosition = strpos($html, '>Venue Availability Confirmation</p>');

        $this->assertNotFalse($supplyReviewPosition);
        $this->assertNotFalse($venueReviewPosition);
        $this->assertLessThan($supplyReviewPosition, $venueReviewPosition);
        $this->assertSame(1, substr_count($html, 'Current stage: Facility Availability Confirmation'));

        $facilityRequest->forceFill([
            'supply_office_review_status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
        ])->save();

        $this->actingAs($requester)
            ->get(route('request.show', $facilityRequest))
            ->assertOk()
            ->assertSee('Current stage: Supply Office Availability Confirmation')
            ->assertSee('Pending Supply Office Availability Confirmation')
            ->assertDontSee('Pending Equipment Custodian Approval');

        $facilityRequest->update(['supply_office_review_status' => 'confirmed']);

        $this->actingAs($requester)
            ->get(route('request.show', $facilityRequest))
            ->assertOk()
            ->assertSee('Current stage: Final Approval')
            ->assertSee('Pending Final Approval')
            ->assertDontSee('Pending Equipment Custodian Approval')
            ->assertDontSee('>Equipment Review</p>', false);
    }

    public function test_request_progress_identifies_the_next_workflow_action(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-WORKFLOW-NEXT-ACTION',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Workflow Next Action Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $this->actingAs($requester)
            ->get(route('request.show', $facilityRequest))
            ->assertOk()
            ->assertSee('Workflow progress')
            ->assertSee('Next action:')
            ->assertSee('Waiting for the assigned facility custodian to confirm availability.');
    }

    public function test_request_details_show_stage_specific_pending_and_approval_messages_with_person_and_role(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Juan Dela Cruz']);

        $pendingRequest = FacilityRequest::create([
            'control_number' => 'TEST-PENDING-ROLE-MESSAGE',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Pending Approval Message Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Gymnasium'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'confirmed',
            'priority' => 'regular',
        ]);

        $approvedRequest = FacilityRequest::create([
            'control_number' => 'TEST-APPROVED-ROLE-MESSAGE',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Approved Approval Message Test',
            'expected_participants' => 25,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'approved_by' => 'Juan Dela Cruz',
            'approved_by_id' => $admin->id,
            'approved_date' => now(),
            'priority' => 'regular',
        ]);

        $this->actingAs($requester)
            ->get(route('request.show', $pendingRequest))
            ->assertOk()
            ->assertSee('Pending Equipment Custodian Approval')
            ->assertDontSee('Waiting for review');

        $this->actingAs($requester)
            ->get(route('request.show', $approvedRequest))
            ->assertOk()
            ->assertSee('Reservation approved')
            ->assertSee('This reservation request was approved by the PIT Supply Office on')
            ->assertSee('Final approver: Juan Dela Cruz.')
            ->assertDontSee('approved by Juan Dela Cruz, Supply Office');
    }

    public function test_request_details_groups_consecutive_dates_and_displays_activity_items_and_status(): void
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-REQUEST-DETAILS-DATES',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Three-Day Workshop',
            'expected_participants' => 30,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-03',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'venue' => ['Gymnasium'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 2],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'confirmed',
            'priority' => 'regular',
        ]);

        $response = $this->withViewErrors([])
            ->actingAs($requester)
            ->get(route('request.show', $facilityRequest));

        $response->assertOk();
        $response->assertSee('Three-Day Workshop');
        $response->assertSee('Sep 1, 2026 – Sep 3, 2026');
        $response->assertSee('Sound System');
        $response->assertSee('Qty 2');
        $response->assertSee('Pending Equipment Custodian Approval');
        $response->assertSee('The facility custodian and Supply Office confirmed availability. The assigned equipment custodian is now reviewing this request.');
        $response->assertDontSee('Current approver');
        $response->assertDontSee('The request will continue through the existing approval workflow without changing the backend process.');
    }

    public function test_repeated_custodian_endorsement_is_idempotent_and_closes_its_transaction()
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        Venue::create(['name' => 'Gymnasium', 'custodian_id' => $venueCustodian->id]);
        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-APPROVAL-RETRY',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Retry Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Gymnasium'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $initialTransactionLevel = DB::transactionLevel();

        $this->actingAs($venueCustodian)->post(route('request.custodian.verify', $facilityRequest))->assertRedirect();
        $this->actingAs($venueCustodian)->post(route('request.custodian.verify', $facilityRequest))->assertRedirect();

        $this->assertSame(1, $facilityRequest->fresh()->histories()
            ->where('action', 'custodian_endorsed')
            ->where('user_id', $venueCustodian->id)
            ->count());
        $this->assertSame($initialTransactionLevel, DB::transactionLevel());
    }

    public function test_supply_final_approval_uses_current_schema_and_records_history()
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $admin = User::factory()->create(['role' => 'admin']);

        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-APPROVAL-002',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Final Approval Test',
            'expected_participants' => 20,
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('request.supply.final-approval', $facilityRequest), ['notes' => 'Final approval']);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $facilityRequest->refresh();

        $this->assertSame('approved', $facilityRequest->status);
        $this->assertSame($admin->name, $facilityRequest->approved_by);
        $this->assertDatabaseHas('request_histories', [
            'facility_request_id' => $facilityRequest->id,
            'action' => 'final_approved',
            'user_id' => $admin->id,
        ]);
    }

    public function test_full_request_workflow()
    {
        /** @var User $requester */
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        /** @var User $venueCustodian */
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        /** @var User $equipmentCustodian */
        $equipmentCustodian = User::factory()->create(['role' => 'custodian-equipment']);
        /** @var User $admin */
        $admin = User::factory()->create(['role' => 'admin']);

        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $venueCustodian->id,
        ]);

        Equipment::factory()->create([
            'name' => 'Sound System',
            'custodian_id' => $equipmentCustodian->id,
            'quantity' => 5,
            'quantity_available' => 5,
        ]);

        $facilityRequest = FacilityRequest::create([
            'control_number' => 'TEST-001',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Seminar',
            'expected_participants' => 50,
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 2],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'supply_office_review_status' => 'pending',
            'priority' => 'regular',
        ]);

        $this->assertEquals('pending', $facilityRequest->status);
        $this->assertEquals('regular', $facilityRequest->priority);

        $response = $this->actingAs($venueCustodian)
            ->post(route('custodian.update'), [
                'id' => $facilityRequest->id,
                'action' => 'approve',
                'notes' => 'Approved',
            ]);
        $response->assertRedirect();
        $facilityRequest->refresh();
        $this->assertSame('approved', $facilityRequest->venue_status);

        $this->actingAs($admin)
            ->post(route('supply-office.requests.availability-review'), [
                'id' => $facilityRequest->id,
                'decision' => 'available',
            ])
            ->assertRedirect(route('supply-office.index'))
            ->assertSessionHasNoErrors();

        $response = $this->actingAs($equipmentCustodian)
            ->post(route('custodian.update'), [
                'id' => $facilityRequest->id,
                'action' => 'approve',
                'notes' => 'Approved',
            ]);
        $response->assertRedirect();
        $facilityRequest->refresh();
        $this->assertSame('approved', $facilityRequest->equipment_status);

        $response = $this->actingAs($admin)
            ->post(route('request.supply.final-approval', $facilityRequest), [
                'notes' => 'Final approval',
            ]);
        $response->assertRedirect();
        $facilityRequest->refresh();
        $this->assertSame('approved', $facilityRequest->status);
        $this->assertSame($admin->name, $facilityRequest->approved_by);
        $this->assertDatabaseHas('request_histories', [
            'facility_request_id' => $facilityRequest->id,
            'action' => 'final_approved',
            'user_id' => $admin->id,
        ]);

        $this->travelTo($facilityRequest->getRequestedEndDateTime()->addMinute());
        $response = $this->actingAs($equipmentCustodian)
            ->post(route('custodian.update'), [
                'id' => $facilityRequest->id,
                'action' => 'return',
                'notes' => 'Returned',
                'equipment' => ['Sound System' => 2],
            ]);
        $response->assertRedirect();
        $facilityRequest->refresh();
        $this->assertSame('fulfilled', $facilityRequest->equipment_returned_status);
    }
}
