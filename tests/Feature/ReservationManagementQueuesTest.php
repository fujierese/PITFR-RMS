<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Support\ReservationQueues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * FIX-02: role- and resource-based Reservation Management lists and sidebar.
 */
class ReservationManagementQueuesTest extends TestCase
{
    use RefreshDatabase;

    private User $gymKeeper;
    private User $courtKeeper;
    private User $projectorKeeper;
    private User $speakerKeeper;
    private User $staff;
    private User $admin;
    private User $requestor;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->gymKeeper = User::factory()->create(['role' => 'custodian-venue']);
        $this->courtKeeper = User::factory()->create(['role' => 'custodian-venue']);
        $this->projectorKeeper = User::factory()->create(['role' => 'custodian-equipment']);
        $this->speakerKeeper = User::factory()->create(['role' => 'custodian-equipment']);
        $this->staff = User::factory()->create(['role' => 'supply_office']);
        $this->admin = User::factory()->create(['role' => 'admin', 'username' => config('pitfr.final_approver_username')]);
        $this->requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Venue::create(['name' => 'Gymnasium', 'capacity' => 300, 'custodian_id' => $this->gymKeeper->id, 'is_active' => true]);
        Venue::create(['name' => 'Covered Court', 'capacity' => 300, 'custodian_id' => $this->courtKeeper->id, 'is_active' => true]);
        Equipment::create(['name' => 'Projector', 'custodian_id' => $this->projectorKeeper->id, 'quantity' => 5, 'quantity_available' => 5]);
        Equipment::create(['name' => 'Speaker', 'custodian_id' => $this->speakerKeeper->id, 'quantity' => 5, 'quantity_available' => 5]);
    }

    private function request(array $extra = []): FacilityRequest
    {
        $date = now()->addDays(7)->toDateString();
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-Q-' . random_int(10000, 99999),
            'date_requested' => now()->toDateString(),
            'department' => 'IT',
            'name_of_activity' => 'Queue test',
            'expected_participants' => 40,
            'start_date' => $date,
            'end_date' => $date,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Gymnasium'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $this->requestor->id,
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'approved',
            'supply_office_review_status' => 'pending',
        ], $extra));
        $request->syncRelationalItems();

        return $request->fresh();
    }

    private function lists(User $user): array
    {
        ReservationQueues::forget($user);

        return ReservationQueues::for($user);
    }

    public function test_each_role_has_its_reservation_management_items_and_no_rejected_list(): void
    {
        $custodian = $this->actingAs($this->gymKeeper)->get(route('custodian.index', ['filter' => 'all']))->assertOk()->getContent();
        foreach (['Reservation Management', 'All Requests', 'Pending Requests', 'For Rescheduling', 'For Revision', 'Confirmed Requests'] as $label) {
            $this->assertStringContainsString($label, $custodian);
        }
        $this->assertStringNotContainsString('Rejected Requests', $custodian);
        $this->assertStringNotContainsString('>Approved Requests<', $custodian);

        $staff = $this->actingAs($this->staff)->get(route('supply-office.requests.pending'))->assertOk()->getContent();
        foreach (['Pending Requests', 'For Rescheduling', 'For Revision', 'Confirmed Requests'] as $label) {
            $this->assertStringContainsString($label, $staff);
        }
        $this->assertStringNotContainsString('Rejected Requests', $staff);
        $this->assertStringNotContainsString(route('supply-office.requests.final-approval'), $staff);

        $admin = $this->actingAs($this->admin)->get(route('supply-office.requests.pending'))->assertOk()->getContent();
        foreach (['Pending Requests', 'For Rescheduling', 'For Revision', 'Final Approval', 'Approved Requests'] as $label) {
            $this->assertStringContainsString($label, $admin);
        }
        $this->assertStringNotContainsString('Rejected Requests', $admin);
        $this->assertStringNotContainsString(route('supply-office.requests.confirmed'), $admin);
    }

    public function test_multi_venue_confirmations_are_separate_and_not_an_approval(): void
    {
        $request = $this->request(['venue' => ['Gymnasium', 'Covered Court']]);
        $other = $this->request(['venue' => ['Covered Court']]);

        $this->assertContains($request->id, $this->lists($this->gymKeeper)['pending']);
        $this->assertNotContains($other->id, $this->lists($this->gymKeeper)['all'], 'Only requests with the custodian\'s own venue.');

        $this->actingAs($this->gymKeeper)->post(route('request.custodian.verify', $request))->assertSessionHasNoErrors();
        $this->assertContains($request->id, $this->lists($this->gymKeeper)['confirmed']);
        $this->assertContains($request->id, $this->lists($this->courtKeeper)['pending']);
        $this->assertSame('pending', $request->fresh()->status, 'A custodian confirmation is not an approval.');

        // Filtered on the server: the gym custodian's list never shows the court-only request.
        $this->actingAs($this->gymKeeper)->get(route('custodian.index', ['filter' => 'all']))->assertOk()
            ->assertSee($request->control_number)->assertDontSee($other->control_number);
        $this->actingAs($this->gymKeeper)->get(route('custodian.index', ['filter' => 'confirmed']))->assertSee($request->control_number);
        $this->actingAs($this->courtKeeper)->get(route('custodian.index', ['filter' => 'pending']))->assertSee($request->control_number);
        // Each venue's verification is shown on its own.
        $this->actingAs($this->courtKeeper)->get(route('request.show', $request))->assertOk()
            ->assertSee('Facility verification')->assertSee('Confirmed by ' . $this->gymKeeper->name)->assertSee('Waiting for ' . $this->courtKeeper->name);
    }

    public function test_multi_equipment_endorsements_are_separate(): void
    {
        $request = $this->request([
            'venue_status' => 'approved', 'supply_office_review_status' => 'confirmed',
            'equipment' => ['Projector', 'Speaker'], 'equipment_quantities' => ['Projector' => 1, 'Speaker' => 2],
            'equipment_status' => 'pending', 'equipment_custodian_statuses' => [],
        ]);

        $this->assertContains($request->id, $this->lists($this->projectorKeeper)['pending']);
        $this->assertContains($request->id, $this->lists($this->speakerKeeper)['pending']);

        $this->actingAs($this->projectorKeeper)->post(route('request.custodian.verify', $request))->assertSessionHasNoErrors();
        $this->assertContains($request->id, $this->lists($this->projectorKeeper)['confirmed']);
        $this->assertContains($request->id, $this->lists($this->speakerKeeper)['pending']);
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_supply_office_and_admin_lists_follow_the_workflow(): void
    {
        $request = $this->request(['venue_status' => 'approved']);
        $this->assertContains($request->id, $this->lists($this->staff)['pending']);
        $this->assertContains($request->id, $this->lists($this->admin)['pending']);
        $this->actingAs($this->staff)->get(route('supply-office.requests.pending'))->assertSee($request->control_number);

        $request->update(['supply_office_review_status' => 'confirmed']);
        $this->assertContains($request->id, $this->lists($this->staff)['confirmed']);
        $this->assertContains($request->id, $this->lists($this->admin)['final_approval']);
        $this->actingAs($this->staff)->get(route('supply-office.requests.confirmed'))->assertOk()->assertSee($request->control_number);
        $this->actingAs($this->admin)->get(route('supply-office.requests.final-approval'))->assertOk()->assertSee($request->control_number);

        $request->update(['status' => 'approved']);
        $this->assertContains($request->id, $this->lists($this->admin)['approved']);
        $this->assertNotContains($request->id, $this->lists($this->admin)['final_approval']);
    }

    public function test_rescheduling_and_revision_lists(): void
    {
        $reschedule = $this->request(['status' => 'needs_reschedule']);
        $revision = $this->request();
        $revision->addHistory('revision_requested', 'Please attach the endorsement letter.');

        foreach ([$this->staff, $this->admin, $this->gymKeeper] as $user) {
            $this->assertContains($reschedule->id, $this->lists($user)['rescheduling']);
            $this->assertContains($revision->id, $this->lists($user)['revision']);
        }
        $this->actingAs($this->staff)->get(route('supply-office.requests.revision'))->assertOk()->assertSee($revision->control_number)->assertSee('For Revision');
        $this->actingAs($this->staff)->get(route('supply-office.requests.needs-reschedule'))->assertOk()->assertSee($reschedule->control_number)->assertSee('For Rescheduling');

        // Once the requestor resubmits, it leaves For Revision.
        $revision->addHistory('requestor_edited', 'Updated the request.');
        $this->assertNotContains($revision->id, $this->lists($this->staff)['revision']);
    }

    public function test_sidebar_counts_match_the_lists(): void
    {
        $this->request(['venue_status' => 'approved']);
        $this->request(['venue_status' => 'approved']);

        $this->assertSame(2, ReservationQueues::counts($this->staff)['pending']);
        $this->actingAs($this->staff)->get(route('supply-office.requests.pending'))->assertOk()
            ->assertSeeInOrder(['Pending Requests', '2'], false);
    }
}
