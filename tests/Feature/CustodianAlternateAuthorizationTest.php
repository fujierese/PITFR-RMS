<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustodianAlternateAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_custodian_requests_are_sorted_by_reservation_date_and_time_ascending_by_default(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Venue::create([
            'name' => 'Sorting Test Venue',
            'custodian_id' => $custodian->id,
        ]);

        $december = FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Sorting Test Venue'],
            'start_date' => '2026-12-01',
            'start_time' => '09:00',
        ]);
        $septemberAfternoon = FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Sorting Test Venue'],
            'start_date' => '2026-09-15',
            'start_time' => '14:00',
        ]);
        $septemberMorning = FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Sorting Test Venue'],
            'start_date' => '2026-09-15',
            'start_time' => '08:00',
        ]);

        $response = $this->actingAs($custodian)->get(route('custodian.index'));

        $response->assertOk();
        $response->assertViewHas('requests', function ($requests) use ($septemberMorning, $septemberAfternoon, $december): bool {
            return $requests->pluck('id')->all() === [
                $septemberMorning->id,
                $septemberAfternoon->id,
                $december->id,
            ];
        });
    }

    public function test_custodian_dashboard_is_an_overview_separate_from_all_requests(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Venue::create([
            'name' => 'Dashboard Test Venue',
            'custodian_id' => $custodian->id,
        ]);
        FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Dashboard Test Venue'],
            'name_of_activity' => 'Venue check waiting',
            'start_date' => now()->addDays(2)->toDateString(),
            'start_time' => '09:00',
            'venue_status' => 'pending',
            'supply_office_review_status' => 'pending',
        ]);
        FacilityRequest::factory()->approved()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Dashboard Test Venue'],
            'name_of_activity' => 'Approved future booking',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $dashboardResponse = $this->actingAs($custodian)->get(route('custodian.index'));
        $todayCalendarUrl = route('calendar.index', [
            'date' => now()->setTimezone(config('app.timezone', 'Asia/Manila'))->format('Y-m-d'),
        ]);

        $dashboardResponse->assertOk()
            ->assertViewIs('custodian.dashboard')
            ->assertSee('Custodian Workspace')
            ->assertSee('Welcome, ' . ($custodian->first_name ?: $custodian->name))
            ->assertSee('Waiting for Review')
            ->assertDontSee('Search requests, facilities, equipment')
            ->assertDontSee('name="search"', false)
            ->assertSee('data-calendar-today-link', false)
            ->assertSee('href="' . $todayCalendarUrl . '"', false)
            ->assertSee('Availability Review Required') // FIX-08 heading
            ->assertSee('1 waiting')
            ->assertSee('Venue check waiting')
            ->assertSee('Availability check required')
            ->assertDontSee('Awaiting facility &amp; equipment review', false)
            ->assertSee('Upcoming &amp; Active Reservations', false)
            ->assertSee('Approved future booking')
            ->assertDontSee('Upcoming Requests');

        $allRequestsResponse = $this->get(route('custodian.index', ['filter' => 'all']));

        $allRequestsResponse->assertOk()
            ->assertViewIs('custodian.index')
            ->assertSee('All Requests')
            ->assertSee('Search requests');
    }

    public function test_equipment_dashboard_only_queues_reviews_after_supply_office_confirmation(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-equipment']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Equipment::create([
            'name' => 'Dashboard Projector',
            'custodian_id' => $custodian->id,
            'quantity' => 5,
            'quantity_available' => 5,
        ]);

        FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'equipment' => ['Dashboard Projector'],
            'equipment_quantities' => ['Dashboard Projector' => 1],
            'name_of_activity' => 'Still waiting for Supply Office',
            'supply_office_review_status' => 'pending',
        ]);
        FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'equipment' => ['Dashboard Projector'],
            'equipment_quantities' => ['Dashboard Projector' => 2],
            'name_of_activity' => 'Ready for equipment review',
            'supply_office_review_status' => 'confirmed',
        ]);

        $response = $this->actingAs($custodian)->get(route('custodian.index'));

        $response->assertOk()
            ->assertViewIs('custodian.dashboard')
            ->assertSee('Equipment Review Required')
            ->assertSee('1 waiting')
            ->assertSee('Ready for equipment review')
            ->assertSee('Dashboard Projector')
            ->assertSee('× 2', false)
            ->assertDontSee('Still waiting for Supply Office');
    }

    public function test_custodian_dashboard_groups_equipment_by_venue_and_orders_schedules_by_start_time(): void
    {
        // A date in the future, so the request stays on the dashboard.
        $scheduleDate = now()->addDays(7)->toDateString();
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $chic = Venue::create([
            'name' => 'Conference Hall',
            'custodian_id' => $custodian->id,
        ]);
        $court = Venue::create([
            'name' => 'Covered Court',
            'custodian_id' => $custodian->id,
        ]);
        $request = FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => [$chic->name, $court->name],
            'equipment' => ['Wireless Microphone', 'Sound System'],
            'start_date' => $scheduleDate,
            'end_date' => $scheduleDate,
            'start_time' => '08:00',
            'end_time' => '17:00',
            'reservation_duration' => 'specific_time',
            'status' => 'pending',
            'venue_status' => 'pending',
            'supply_office_review_status' => 'pending',
        ]);
        $request->requestVenues()->forceDelete();
        $chicSchedule = $request->requestVenues()->create([
            'venue_id' => $chic->id,
            'name' => $chic->name,
            'start_date' => $scheduleDate,
            'end_date' => $scheduleDate,
            'start_time' => '12:00',
            'end_time' => '17:00',
            'reservation_duration' => 'specific_time',
        ]);
        $courtSchedule = $request->requestVenues()->create([
            'venue_id' => $court->id,
            'name' => $court->name,
            'start_date' => $scheduleDate,
            'end_date' => $scheduleDate,
            'start_time' => '08:00',
            'end_time' => '12:00',
            'reservation_duration' => 'specific_time',
        ]);
        $request->requestEquipment()->forceDelete();
        $request->requestEquipment()->create([
            'request_venue_id' => $chicSchedule->id,
            'name' => 'Wireless Microphone',
            'quantity' => 2,
        ]);
        $request->requestEquipment()->create([
            'request_venue_id' => $chicSchedule->id,
            'name' => 'Sound System',
            'quantity' => 1,
        ]);
        $request->requestEquipment()->create([
            'request_venue_id' => $courtSchedule->id,
            'name' => 'Wireless Microphone',
            'quantity' => 1,
        ]);

        $response = $this->actingAs($custodian)->get(route('custodian.index'));

        $response->assertOk()
            ->assertViewIs('custodian.dashboard')
            ->assertSee('Facility schedules')
            ->assertSee('Equipment requested')
            ->assertSee('Wireless Microphone')
            ->assertSee('× 2', false)
            ->assertSee('× 1', false)
            ->assertSee('Your facility');

        $html = $response->getContent();
        $scheduleSectionPosition = strpos($html, 'Facility schedules');
        $courtPosition = strpos($html, 'Covered Court', $scheduleSectionPosition);
        $chicPosition = strpos($html, 'Conference Hall', $scheduleSectionPosition);
        $this->assertNotFalse($courtPosition);
        $this->assertNotFalse($chicPosition);
        $this->assertLessThan($chicPosition, $courtPosition);

        $listResponse = $this->get(route('custodian.index', ['filter' => 'all']));
        $listResponse->assertOk()
            ->assertViewIs('custodian.index')
            ->assertSee('Facility schedules and requested equipment')
            ->assertSee('Equipment requested')
            ->assertSee('Wireless Microphone')
            ->assertSee('× 2', false);
    }

    public function test_equipment_included_with_a_venue_still_requires_equipment_custodian_review(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-equipment']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Equipment::create([
            'name' => 'Sound System',
            'custodian_id' => $custodian->id,
            'quantity' => 2,
            'quantity_available' => 2,
        ]);
        $facilityRequest = FacilityRequest::factory()->create([
            'requested_by_id' => $requester->id,
            'venue' => ['Balay Alumni'],
            'equipment' => ['Sound System'],
            'equipment_quantities' => ['Sound System' => 1],
        ]);

        $this->assertSame([$custodian->id], $facilityRequest->getAssignedEquipmentCustodianIds());
        $this->assertSame(['Sound System' => 1], $facilityRequest->getAssignedEquipmentForCustodian($custodian->id));
    }

    public function test_custodian_assignments_summary_cards_use_readable_contrast(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        Venue::create([
            'name' => 'Readable Summary Venue',
            'custodian_id' => $custodian->id,
        ]);

        $response = $this->actingAs($custodian)->get(route('custodian.assignments'));

        $response->assertOk()
            ->assertSee('bg-slate-50', false)
            ->assertSee('Assigned Facilities')
            ->assertSee('text-slate-600', false)
            ->assertSee('text-slate-900', false)
            ->assertSee('facility assigned')
            ->assertSee('Assigned facility:')
            ->assertSee('bg-emerald-50', false);
    }

    public function test_generic_custodian_assignments_hide_empty_resource_sections_and_label_edit_fields(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian']);
        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $custodian->id,
            'capacity' => 300,
        ]);

        $venueOnlyResponse = $this->actingAs($custodian)->get(route('custodian.assignments'));

        $venueOnlyResponse->assertOk()
            ->assertSee('Assigned Facilities')
            ->assertSee('Total Assignments')
            ->assertDontSee('Assigned Equipment')
            ->assertDontSee('0 total')
            ->assertSee('Facility name')
            ->assertSee('Capacity')
            ->assertSee('Conference Hall & Interaction Center (CHIC)');

        Equipment::create([
            'name' => 'Assigned Test Equipment',
            'custodian_id' => $custodian->id,
            'quantity' => 3,
            'quantity_available' => 3,
        ]);

        $bothResourcesResponse = $this->get(route('custodian.assignments'));

        $bothResourcesResponse->assertOk()
            ->assertSee('Assigned Facilities')
            ->assertSee('Assigned Equipment')
            ->assertSee('Total Assignments')
            ->assertSee('Equipment name')
            ->assertSee('Total quantity')
            ->assertSee('Available quantity');
    }

    public function test_generic_custodian_with_only_equipment_does_not_show_empty_venue_section(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian']);
        Equipment::create([
            'name' => 'Equipment Only Assignment',
            'custodian_id' => $custodian->id,
            'quantity' => 2,
            'quantity_available' => 2,
        ]);

        $response = $this->actingAs($custodian)->get(route('custodian.assignments'));

        $response->assertOk()
            ->assertSee('Assigned Equipment')
            ->assertSee('Total Assignments')
            ->assertDontSee('Assigned Facilities')
            ->assertDontSee('0 total');
    }

    public function test_generic_custodian_without_resources_sees_one_clear_empty_state(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian']);

        $response = $this->actingAs($custodian)->get(route('custodian.assignments'));

        $response->assertOk()
            ->assertDontSee('Assigned Facilities')
            ->assertDontSee('Assigned Equipment')
            ->assertDontSee('0 total')
            ->assertSee('No resources are currently assigned to you.')
            ->assertSee('Contact an administrator if you believe this is incorrect.');

        $this->assertSame(1, substr_count($response->getContent(), 'No resources are currently assigned to you.'));
    }

    protected function makeRequestForFan(string $fanName, User $primaryCustodian, User $alternateCustodian): FacilityRequest
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => User::factory()->create(['role' => 'custodian-venue'])->id,
        ]);

        Equipment::create([
            'name' => $fanName,
            'custodian_id' => $primaryCustodian->id,
            'authorized_custodian_ids' => [$alternateCustodian->id],
            'quantity' => 4,
            'quantity_available' => 4,
        ]);

        $request = FacilityRequest::create([
            'control_number' => 'TEST-FAN-OR-' . strtoupper(str_replace(' ', '-', $fanName)),
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Fan Authorization Test',
            'expected_participants' => 25,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [$fanName],
            'equipment_quantities' => [$fanName => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'equipment_custodian_statuses' => [],
            'priority' => 'regular',
        ]);

        $request->syncRelationalItems();

        return $request;
    }

    public function test_primary_or_alternate_custodian_can_satisfy_equipment_approval(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        $request = $this->makeRequestForFan('Iwata Cooler Fans', $primary, $alternate);

        $response = $this->actingAs($alternate)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Approved by alternate custodian']);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('approved', $request->equipment_status);
        $this->assertDatabaseHas('request_histories', [
            'facility_request_id' => $request->id,
            'user_id' => $alternate->id,
            'action' => 'custodian_endorsed',
        ]);
    }

    public function test_equipment_custodian_rejection_appears_in_rejected_requests(): void
    {
        $primary = User::factory()->create(['username' => 'rejecting-custodian', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'alternate-custodian', 'role' => 'custodian-equipment']);
        $request = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);

        $this->actingAs($primary)
            ->post(route('request.custodian.reject', $request), ['decline_reason' => 'maintenance', 'notes' => 'Equipment unavailable'])
            ->assertRedirect();

        $request->refresh();
        // Declining equipment no longer rejects the reservation (Additional Enhancements, part 1).
        $this->assertSame('pending', $request->status);
        $this->assertSame('rejected', $request->equipment_status);
        $this->assertSame('rejected', $request->getCustodianEquipmentStatus($primary->id));

        $this->actingAs($primary)
            ->get(route('custodian.index', ['filter' => 'rejected']))
            ->assertOk()
            ->assertSee($request->control_number);
    }

    public function test_equipment_custodian_list_does_not_repeat_return_status_under_equipment_name(): void
    {
        $primary = User::factory()->create(['username' => 'equipment-custodian', 'role' => 'custodian-equipment']);
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);

        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => User::factory()->create(['role' => 'custodian-venue'])->id,
        ]);

        Equipment::create([
            'name' => 'Industrial Fans',
            'custodian_id' => $primary->id,
            'quantity' => 4,
            'quantity_available' => 4,
        ]);

        $request = FacilityRequest::create([
            'control_number' => 'TEST-RETURN-STATUS',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Return Status Duplicate Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Industrial Fans'],
            'equipment_quantities' => ['Industrial Fans' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'equipment_returned_status' => 'pending',
            'equipment_custodian_statuses' => [],
            'priority' => 'regular',
        ]);

        $request->syncRelationalItems();

        $this->actingAs($primary)
            ->get(route('custodian.index'))
            ->assertOk()
            ->assertSee('Industrial Fans')
            ->assertDontSee('<p class="mt-1 text-xs text-slate-500">Pending</p>');
    }

    public function test_l_almerino_can_endorse_fan_equipment(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        foreach (['Industrial Fans', 'Iwata Cooler Fans'] as $fanName) {
            $request = $this->makeRequestForFan($fanName, $primary, $alternate);

            $response = $this->actingAs($primary)
                ->post(route('request.custodian.verify', $request), ['notes' => 'Approved by primary']);

            $response->assertRedirect();
            $this->assertSame('approved', $request->fresh()->equipment_status);
            $this->assertDatabaseHas('request_histories', [
                'facility_request_id' => $request->id,
                'user_id' => $primary->id,
                'action' => 'custodian_endorsed',
            ]);
        }
    }

    public function test_jr_villas_can_endorse_fan_equipment(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        foreach (['Industrial Fans', 'Iwata Cooler Fans'] as $fanName) {
            $request = $this->makeRequestForFan($fanName, $primary, $alternate);

            $response = $this->actingAs($alternate)
                ->post(route('request.custodian.verify', $request), ['notes' => 'Approved by alternate']);

            $response->assertRedirect();
            $this->assertSame('approved', $request->fresh()->equipment_status);
            $this->assertDatabaseHas('request_histories', [
                'facility_request_id' => $request->id,
                'user_id' => $alternate->id,
                'action' => 'custodian_endorsed',
            ]);
        }
    }

    public function test_second_authorized_custodian_cannot_create_duplicate_approval_after_or_rule_is_satisfied(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);
        $request = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);

        $firstResponse = $this->actingAs($primary)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Approved first']);
        $firstResponse->assertRedirect();
        $this->assertSame('approved', $request->fresh()->equipment_status);

        $secondResponse = $this->actingAs($alternate)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Second attempt']);
        $secondResponse->assertRedirect();
        $this->assertSame('approved', $request->fresh()->equipment_status);
        $this->assertSame(1, $request->fresh()->histories()
            ->where('action', 'custodian_endorsed')
            ->where('user_id', $primary->id)
            ->count());
    }

    public function test_same_user_duplicate_endorsement_is_idempotent(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);
        $request = $this->makeRequestForFan('Iwata Cooler Fans', $primary, $alternate);

        $first = $this->actingAs($primary)->post(route('request.custodian.verify', $request), ['notes' => 'First approval']);
        $first->assertRedirect();

        $second = $this->actingAs($primary)->post(route('request.custodian.verify', $request), ['notes' => 'Second approval']);
        $second->assertRedirect();

        $this->assertSame(1, $request->fresh()->histories()
            ->where('action', 'custodian_endorsed')
            ->where('user_id', $primary->id)
            ->count());
    }

    public function test_unauthorized_custodian_cannot_endorse_equipment(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);
        $unauthorized = User::factory()->create(['name' => 'Unauthorized Custodian', 'role' => 'custodian-equipment']);

        $request = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);

        $response = $this->actingAs($unauthorized)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Unauthorized']);

        $response->assertStatus(403);
        $this->assertNotSame('approved', $request->fresh()->equipment_status);
    }

    public function test_non_custodian_cannot_endorse_equipment_directly(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);
        $requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);

        $request = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);

        $response = $this->actingAs($requestor)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Non-custodian attempt']);

        $response->assertStatus(403);
        $this->assertNotSame('approved', $request->fresh()->equipment_status);
    }

    public function test_industrial_fans_only_accepts_either_authorized_custodian(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        $requestA = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);
        $this->actingAs($primary)->post(route('request.custodian.verify', $requestA), ['notes' => 'Primary'])->assertRedirect();
        $this->assertSame('approved', $requestA->fresh()->equipment_status);

        $requestB = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);
        $this->actingAs($alternate)->post(route('request.custodian.verify', $requestB), ['notes' => 'Alternate'])->assertRedirect();
        $this->assertSame('approved', $requestB->fresh()->equipment_status);
    }

    public function test_iwata_cooler_fans_only_accepts_either_authorized_custodian(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        $requestA = $this->makeRequestForFan('Iwata Cooler Fans', $primary, $alternate);
        $this->actingAs($primary)->post(route('request.custodian.verify', $requestA), ['notes' => 'Primary'])->assertRedirect();
        $this->assertSame('approved', $requestA->fresh()->equipment_status);

        $requestB = $this->makeRequestForFan('Iwata Cooler Fans', $primary, $alternate);
        $this->actingAs($alternate)->post(route('request.custodian.verify', $requestB), ['notes' => 'Alternate'])->assertRedirect();
        $this->assertSame('approved', $requestB->fresh()->equipment_status);
    }

    public function test_fan_or_rule_remains_valid_for_mixed_equipment_requests(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);
        $otherCustodian = User::factory()->create(['name' => 'Other Equipment Custodian', 'role' => 'custodian-equipment']);

        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => User::factory()->create(['role' => 'custodian-venue'])->id,
        ]);

        Equipment::create([
            'name' => 'Sound System',
            'custodian_id' => $otherCustodian->id,
            'authorized_custodian_ids' => [],
            'quantity' => 2,
            'quantity_available' => 2,
        ]);

        Equipment::create([
            'name' => 'Industrial Fans',
            'custodian_id' => $primary->id,
            'authorized_custodian_ids' => [$alternate->id],
            'quantity' => 8,
            'quantity_available' => 8,
        ]);

        Equipment::create([
            'name' => 'Iwata Cooler Fans',
            'custodian_id' => $primary->id,
            'authorized_custodian_ids' => [$alternate->id],
            'quantity' => 4,
            'quantity_available' => 4,
        ]);

        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $request = FacilityRequest::create([
            'control_number' => 'TEST-MIXED-FANS-001',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Mixed Fan Request',
            'expected_participants' => 25,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => ['Industrial Fans', 'Iwata Cooler Fans', 'Sound System'],
            'equipment_quantities' => ['Industrial Fans' => 1, 'Iwata Cooler Fans' => 1, 'Sound System' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'equipment_custodian_statuses' => [],
            'priority' => 'regular',
        ]);
        $request->syncRelationalItems();

        $this->actingAs($alternate)
            ->post(route('request.custodian.verify', $request), ['notes' => 'Alternate fan endorsement'])
            ->assertRedirect();

        $this->assertSame('pending', $request->fresh()->equipment_status);
        $this->assertDatabaseHas('request_histories', [
            'facility_request_id' => $request->id,
            'user_id' => $alternate->id,
            'action' => 'custodian_endorsed',
        ]);
    }

    public function test_quantity_does_not_change_fan_custodian_authorization(): void
    {
        $primary = User::factory()->create(['username' => 'lalmerino', 'name' => 'L. ALMERINO', 'role' => 'custodian-equipment']);
        $alternate = User::factory()->create(['username' => 'jrvillas', 'name' => 'JR. VILLAS', 'role' => 'custodian-equipment']);

        foreach ([1, 3, 4] as $quantity) {
            $request = $this->makeRequestForFan('Industrial Fans', $primary, $alternate);
            $request->equipment_quantities = ['Industrial Fans' => $quantity];
            $request->save();
            $request->syncRelationalItems();

            $response = $this->actingAs($alternate)
                ->post(route('request.custodian.verify', $request), ['notes' => 'Approved at quantity ' . $quantity]);

            $response->assertRedirect();
            $this->assertSame('approved', $request->fresh()->equipment_status);
        }
    }
}
