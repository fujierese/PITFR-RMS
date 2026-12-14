<?php

namespace Tests\Feature;

use App\Models\ActivityProposalVersion;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Support\ActivityStatus;
use App\Support\RequestStatusSummary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PITFR-FIX-01-DEC: the Request Details page (reference case FER-2026-9361) shows the
 * reservation approval, event, equipment return and activity proposal statuses separately.
 */
class RequestDetailsSeparateStatusesTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;

    private User $custodian;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requester = User::factory()->create(['role' => 'requestor']);
        $this->custodian = User::factory()->create(['role' => 'custodian', 'name' => 'Gym Custodian']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fer9361(array $overrides = []): FacilityRequest
    {
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-2026-9361',
            'date_requested' => '2030-04-01',
            'department' => 'Computer Science',
            'name_of_activity' => 'Department Assembly',
            'expected_participants' => 150,
            'start_date' => '2030-04-10',
            'end_date' => '2030-04-10',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'venue' => ['Gymnasium'],
            'equipment' => ['Portable Speaker', 'Projector'],
            'equipment_quantities' => ['Portable Speaker' => 2, 'Projector' => 1],
            'requested_by_id' => $this->requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'approved_date' => '2030-04-05 10:30:00',
        ], $overrides));
        $request->histories()->create(['action' => 'final_approved', 'detail' => 'Approved.', 'occurred_at' => '2030-04-05 10:30:00']);

        return $request;
    }

    public function test_approved_stays_approved_after_the_event_ends_with_equipment_pending(): void
    {
        $request = $this->fer9361();
        Carbon::setTestNow(Carbon::parse('2030-04-10 15:00:00'));

        $this->assertSame('Approved', RequestStatusSummary::approval($request)['label']);
        $this->assertSame('Ended', RequestStatusSummary::event($request)['label']);
        $equipment = RequestStatusSummary::equipment($request);
        $this->assertSame('Pending Return', $equipment['label']);
        $this->assertSame([2, 1], array_column($equipment['items'], 'outstanding'));
        $this->assertNotContains('Missing', array_column($equipment['items'], 'status'), 'Unreturned items are not Missing unless a custodian recorded them.');

        $html = $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()
            ->assertSee('FER-2026-9361')
            ->assertSee('data-status-card="approval"', false)
            ->assertSee('data-status-card="event"', false)
            ->assertSee('data-status-card="equipment"', false)
            ->assertSee('Pending Return')
            ->assertSee('This reservation request was approved by the PIT Supply Office on April 5, 2030 at 10:30 AM.')
            ->assertDontSee('Event Ended — Equipment Return Pending')
            ->assertDontSee('Overall Status')
            ->assertDontSee('Current Workflow Stage')
            ->assertDontSee('PIT Supply Office, Supply Office')
            ->getContent();

        // The workflow tracker covers the approval workflow only.
        $this->assertStringContainsString('data-step="approval"', $html);
        $this->assertStringNotContainsString('data-step="lifecycle"', $html);
        $this->assertStringContainsString('>Supply Office Availability Verification</p>', $html);
    }

    public function test_equipment_return_statuses_follow_the_custodian_records(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-04-11 09:00:00'));
        $request = $this->fer9361(['equipment_returned_status' => 'partial', 'equipment_returned_items' => [
            ['equipment' => ['Portable Speaker' => 2], 'damaged' => ['Portable Speaker' => 1], 'missing' => ['Projector' => 1]],
        ]]);

        $equipment = RequestStatusSummary::equipment($request);
        $this->assertSame('Missing', $equipment['label']);
        $byName = array_column($equipment['items'], null, 'name');
        $this->assertSame('Damaged', $byName['Portable Speaker']['status']);
        $this->assertSame(2, $byName['Portable Speaker']['returned']);
        $this->assertSame('Missing', $byName['Projector']['status']);
        $this->assertSame(0, $byName['Projector']['outstanding']);

        $returned = $this->fer9361(['control_number' => 'FER-2026-9362', 'equipment_returned_status' => 'fulfilled', 'equipment_returned_items' => [
            ['equipment' => ['Portable Speaker' => 2, 'Projector' => 1]],
        ]]);
        $this->assertSame('Returned', RequestStatusSummary::equipment($returned)['label']);
        $this->assertSame('Approved', RequestStatusSummary::approval($returned)['label']);
    }

    public function test_approved_capacity_exception_no_longer_says_requested(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-04-06 09:00:00'));
        $request = $this->fer9361([
            'capacity_exceptions' => ['Gymnasium' => 'The whole department attends.'],
            'capacity_exception_status' => 'approved',
            'capacity_exception_decisions' => ['Gymnasium' => [
                'decision' => 'approved', 'participants' => 150, 'capacity' => 120, 'remarks' => null, 'reason' => null,
                'next_step' => null, 'suggested_venue' => null, 'recommendation' => null,
                'by' => $this->custodian->id, 'by_name' => 'Gym Custodian', 'at' => '2030-04-03T14:15:00+08:00', 'requestor_response' => null,
            ]],
        ]);

        $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()
            ->assertSee('data-capacity-status', false)
            ->assertSee('Capacity Exception</h2>', false)
            ->assertDontSee('Capacity Exception Requested')
            ->assertDontSee('Awaiting Facility Custodian Decision')
            ->assertSee('Registered capacity:')
            ->assertSee('Approved additional capacity:')
            ->assertSee('Gym Custodian')
            ->assertSee('The whole department attends.')
            ->assertSee('it is not the reservation approval');
    }

    public function test_capacity_decision_is_not_invented_when_none_was_recorded(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-04-06 09:00:00'));
        $request = $this->fer9361([
            'status' => 'pending', 'venue_status' => 'pending',
            'capacity_exceptions' => ['Gymnasium' => 'The whole department attends.'],
            'capacity_exception_status' => 'pending',
        ]);

        $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()
            ->assertSee('Awaiting Facility Custodian Decision')
            ->assertDontSee('Decided by:')
            ->assertDontSee('Approved additional capacity:');
    }

    public function test_overdue_final_copy_keeps_the_draft_and_does_not_change_the_approval(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-04-08 09:00:00'));
        $request = $this->fer9361(['proposal_deadline' => '2030-04-07']);
        ActivityProposalVersion::create([
            'facility_request_id' => $request->id, 'version_number' => 1, 'submission_type' => 'draft',
            'file_name' => 'proposal.pdf', 'original_name' => 'proposal.pdf', 'uploaded_by_id' => $this->requester->id,
            'submitted_at' => '2030-04-02 08:00:00', 'review_status' => 'pending',
        ]);

        $proposal = RequestStatusSummary::proposal($request);
        $this->assertSame('Final Copy Overdue', $proposal['label']);
        $this->assertSame('Approved', RequestStatusSummary::approval($request->fresh())['label']);
        $this->assertSame('approved', $request->fresh()->status);

        $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()
            ->assertSee('Final Copy Overdue')
            ->assertSee('The draft remains on record.')
            ->assertSee('The reservation approval is not affected.')
            ->assertSee('Preview')
            ->assertSee('Download');
    }

    public function test_activity_history_uses_the_standard_labels(): void
    {
        $this->assertSame('Request Submitted', ActivityStatus::title('submitted'));
        $this->assertSame('Facility Availability Verified', ActivityStatus::title('custodian_endorsed', 'Facility Gymnasium is available.'));
        $this->assertSame('Equipment Request Endorsed', ActivityStatus::title('custodian_endorsed', 'Equipment: Projector × 1'));
        $this->assertSame('Reservation Availability Verified', ActivityStatus::title('availability_confirmed'));
        $this->assertSame('Capacity Exception Approved', ActivityStatus::title('capacity_exception_approved'));
        $this->assertSame('Capacity Exception Not Approved', ActivityStatus::title('capacity_exception_not_approved'));
        $this->assertSame('Activity Proposal Deadline Assigned', ActivityStatus::title('proposal_deadline_set'));
        $this->assertSame('Reservation Approved', ActivityStatus::title('final_approved'));
        $this->assertSame('Final Copy Submission Overdue', ActivityStatus::title('proposal_overdue'));
        $this->assertSame('Equipment Returned', ActivityStatus::title('equipment_returned', 'Returned: Projector × 1'));
        $this->assertSame('Equipment Missing', ActivityStatus::title('equipment_returned', 'Returned: none. Missing: Projector × 1'));
        $this->assertSame('Equipment Damaged', ActivityStatus::title('equipment_returned', 'Returned: Projector × 1. Damaged: Projector × 1'));

        $request = $this->fer9361();
        $html = $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()->getContent();
        $this->assertStringContainsString('data-history-title>Reservation Approved</p>', $html);
        $this->assertSame(1, substr_count($html, 'data-history-title>Reservation Approved</p>'));
    }
}
