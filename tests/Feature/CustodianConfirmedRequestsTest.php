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
 * DEC15-002: a request the Venue Custodian approved stays in that custodian's Confirmed
 * Requests while it continues through Supply Office availability verification, equipment
 * review (when there is equipment) and final approval.
 */
class CustodianConfirmedRequestsTest extends TestCase
{
    use RefreshDatabase;

    private User $gymKeeper;
    private User $courtKeeper;
    private User $projectorKeeper;
    private User $requestor;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->gymKeeper = User::factory()->create(['role' => 'custodian-venue']);
        $this->courtKeeper = User::factory()->create(['role' => 'custodian-venue']);
        $this->projectorKeeper = User::factory()->create(['role' => 'custodian-equipment']);
        $this->requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Venue::create(['name' => 'Gymnasium', 'capacity' => 300, 'custodian_id' => $this->gymKeeper->id, 'is_active' => true]);
        Venue::create(['name' => 'Covered Court', 'capacity' => 300, 'custodian_id' => $this->courtKeeper->id, 'is_active' => true]);
        Equipment::create(['name' => 'Projector', 'custodian_id' => $this->projectorKeeper->id, 'quantity' => 5, 'quantity_available' => 5]);
    }

    private function request(array $extra = []): FacilityRequest
    {
        $date = now()->addDays(7)->toDateString();
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-D2-' . random_int(10000, 99999),
            'date_requested' => now()->toDateString(),
            'department' => 'IT',
            'name_of_activity' => 'Confirmed list test',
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

    private function page(User $user, string $filter): string
    {
        ReservationQueues::forget($user);

        return $this->actingAs($user)->get(route('custodian.index', ['filter' => $filter]))->assertOk()->getContent();
    }

    public function test_single_venue_request_without_equipment_moves_to_confirmed_after_venue_approval(): void
    {
        $request = $this->request();
        $this->assertStringContainsString($request->control_number, $this->page($this->gymKeeper, 'pending'));

        $this->actingAs($this->gymKeeper)->post(route('request.custodian.verify', $request))->assertSessionHasNoErrors();

        // The approval is persisted on the request and its verification record.
        $fresh = $request->fresh();
        $this->assertSame('approved', $fresh->venue_status);
        $this->assertSame('pending', $fresh->status, 'A venue confirmation is not the final approval.');
        $this->assertSame('pending', $fresh->supply_office_review_status, 'Still awaiting Supply Office availability verification.');
        $this->assertNotNull($fresh->venueConfirmation('Gymnasium'));

        // It is in Confirmed (once), no longer in Pending, and not counted as waiting for review.
        $lists = $this->lists($this->gymKeeper);
        $this->assertSame([$request->id], array_values(array_filter($lists['confirmed'], fn ($id) => $id === $request->id)));
        $this->assertNotContains($request->id, $lists['pending']);
        $this->assertStringContainsString($request->control_number, $this->page($this->gymKeeper, 'confirmed'));
        $this->assertStringNotContainsString($request->control_number, $this->page($this->gymKeeper, 'pending'));
        $this->assertStringContainsString($request->control_number, $this->page($this->gymKeeper, 'all'));

        // Another venue custodian never sees it.
        $this->assertNotContains($request->id, $this->lists($this->courtKeeper)['all']);
        $this->assertStringNotContainsString($request->control_number, $this->page($this->courtKeeper, 'all'));
    }

    public function test_request_with_equipment_reaches_equipment_review_only_after_supply_verification(): void
    {
        $request = $this->request([
            'equipment' => ['Projector'], 'equipment_quantities' => ['Projector' => 1],
            'equipment_status' => 'pending', 'equipment_custodian_statuses' => [],
        ]);

        $this->actingAs($this->gymKeeper)->post(route('request.custodian.verify', $request))->assertSessionHasNoErrors();
        $this->assertSame('approved', $request->fresh()->venue_status);

        // Venue approval alone does not open the equipment review.
        $this->assertContains($request->id, $this->lists($this->gymKeeper)['confirmed']);
        $this->assertNotContains($request->id, $this->lists($this->projectorKeeper)['pending']);
        $this->assertStringNotContainsString($request->control_number, $this->page($this->projectorKeeper, 'pending'));

        // After Supply Office availability verification, equipment review opens; the venue
        // custodian still sees the request under Confirmed.
        $request->fresh()->update(['supply_office_review_status' => 'confirmed']);
        $this->assertContains($request->id, $this->lists($this->projectorKeeper)['pending']);
        $this->assertStringContainsString($request->control_number, $this->page($this->projectorKeeper, 'pending'));
        $this->assertContains($request->id, $this->lists($this->gymKeeper)['confirmed']);
        $this->assertStringContainsString($request->control_number, $this->page($this->gymKeeper, 'confirmed'));

        // Final approval: still in the venue custodian's Confirmed list.
        $request->fresh()->update(['equipment_status' => 'approved', 'status' => 'approved']);
        $this->assertStringContainsString($request->control_number, $this->page($this->gymKeeper, 'confirmed'));
    }

    public function test_outsider_inquiry_waiting_for_igp_is_hidden_from_custodian_lists_and_counts(): void
    {
        $outsider = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);
        $inquiry = $this->request(['requested_by_id' => $outsider->id, 'outsider_stage' => 'submitted']);

        $lists = $this->lists($this->gymKeeper);
        $this->assertNotContains($inquiry->id, $lists['all']);
        $this->assertNotContains($inquiry->id, $lists['pending']);
        $this->assertStringNotContainsString($inquiry->control_number, $this->page($this->gymKeeper, 'all'));
    }
}
