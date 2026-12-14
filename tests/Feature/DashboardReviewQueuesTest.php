<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-08: one review-queue layout on every role's dashboard, with role-specific
 * headings, descriptions, details and actions.
 */
class DashboardReviewQueuesTest extends TestCase
{
    use RefreshDatabase;

    private function request(User $owner, array $extra = []): FacilityRequest
    {
        $date = now()->addDays(6)->toDateString();
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-DQ-' . random_int(1000, 9999),
            'date_requested' => now()->toDateString(),
            'department' => 'IT',
            'name_of_activity' => 'Queue Activity',
            'expected_participants' => 20,
            'start_date' => $date, 'end_date' => $date, 'start_time' => '09:00', 'end_time' => '11:00',
            'venue' => ['Covered Court'], 'equipment' => [], 'equipment_quantities' => [],
            'requested_by_id' => $owner->id,
            'status' => 'pending', 'venue_status' => 'pending', 'equipment_status' => 'approved', 'supply_office_review_status' => 'pending',
        ], $extra));
        $request->syncRelationalItems();

        return $request->fresh();
    }

    public function test_every_role_uses_the_shared_queue_with_its_own_wording(): void
    {
        $venueKeeper = User::factory()->create(['role' => 'custodian-venue']);
        $equipmentKeeper = User::factory()->create(['role' => 'custodian-equipment']);
        $staff = User::factory()->create(['role' => 'supply_office']);
        $admin = User::factory()->create(['role' => 'admin', 'username' => config('pitfr.final_approver_username')]);
        $igp = User::factory()->create(['role' => 'igp']);
        $student = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $outsider = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);
        Venue::create(['name' => 'Covered Court', 'capacity' => 300, 'custodian_id' => $venueKeeper->id, 'is_active' => true]);
        Equipment::create(['name' => 'Projector', 'custodian_id' => $equipmentKeeper->id, 'quantity' => 5, 'quantity_available' => 5]);

        $venueReview = $this->request($student);
        $supplyReview = $this->request($student, ['venue_status' => 'approved']);
        $equipmentReview = $this->request($student, [
            'venue_status' => 'approved', 'supply_office_review_status' => 'confirmed',
            'equipment' => ['Projector'], 'equipment_quantities' => ['Projector' => 2], 'equipment_status' => 'pending', 'equipment_custodian_statuses' => [],
        ]);
        $inquiry = $this->request($outsider, ['outsider_stage' => 'submitted']);

        $venue = $this->actingAs($venueKeeper)->get(route('custodian.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-review-queue', $venue);
        $this->assertStringContainsString('Availability Review Required', $venue);
        $this->assertStringContainsString('report any scheduling conflicts', $venue);
        $this->assertStringContainsString($venueReview->control_number, $venue);
        $this->assertStringContainsString('Check calendar', $venue);

        $equipment = $this->actingAs($equipmentKeeper)->get(route('custodian.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Equipment Review Required', $equipment);
        $this->assertStringContainsString('verify its availability and quantity', $equipment);
        $this->assertStringContainsString($equipmentReview->control_number, $equipment);
        $this->assertStringContainsString('Projector', $equipment);

        $staffHtml = $this->actingAs($staff)->get(route('supply-office.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-review-queue', $staffHtml);
        $this->assertStringContainsString('before proceeding with the Supply Office review', $staffHtml);
        $this->assertStringContainsString($supplyReview->control_number, $staffHtml);
        $this->assertStringNotContainsString('mark unavailable', $staffHtml);

        $adminHtml = $this->actingAs($admin)->get(route('supply-office.index'))->assertOk()->getContent();
        $this->assertStringContainsString('before proceeding with the final reservation decision', $adminHtml);

        $igpHtml = $this->actingAs($igp)->get(route('igp.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Reservation Requests', $igpHtml);
        $this->assertStringContainsString('coordinate with the Supply Office regarding facility availability', $igpHtml);
        $this->assertStringContainsString('data-review-queue-item', $igpHtml);
        $this->assertStringContainsString($inquiry->control_number, $igpHtml);

        // Each role still sees only its own actions.
        $this->assertStringNotContainsString(route('supply-office.requests.availability-review'), $venue);
        $this->assertStringNotContainsString(route('supply-office.requests.availability-review'), $igpHtml);
    }
}
