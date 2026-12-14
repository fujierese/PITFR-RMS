<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PITFR-FIX-03-DEC: one Reservation History page for every role, with each role's
 * records, columns, summary and empty states.
 */
class ReservationHistoryRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $outsider;

    private User $venueCustodian;

    private User $equipmentCustodian;

    private FacilityRequest $studentGym;

    private FacilityRequest $outsiderHall;

    private FacilityRequest $studentProjector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student', 'name' => 'Student Requester']);
        $this->outsider = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider', 'name' => 'Outside Client', 'office_or_organization' => 'Leyte Events Co.']);
        $this->venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        $this->equipmentCustodian = User::factory()->create(['role' => 'custodian-equipment']);
        Venue::create(['name' => 'Gymnasium', 'custodian_id' => $this->venueCustodian->id, 'is_active' => true]);
        Equipment::factory()->create(['name' => 'Projector', 'custodian_id' => $this->equipmentCustodian->id]);

        $this->studentGym = $this->past($this->student, 'HIST-STU-GYM', 'Student Assembly', 'Gymnasium');
        $this->outsiderHall = $this->past($this->outsider, 'HIST-OUT-HALL', 'Client Seminar', 'Function Hall');
        $this->studentProjector = $this->past($this->student, 'HIST-STU-PROJ', 'Film Showing', 'Function Hall', ['Projector' => 1], 'fulfilled');
    }

    private function past(User $requester, string $control, string $activity, string $venue, array $equipment = [], ?string $returned = null): FacilityRequest
    {
        return FacilityRequest::create([
            'control_number' => $control, 'date_requested' => now()->subDays(6)->toDateString(), 'department' => 'History Dept',
            'name_of_activity' => $activity, 'expected_participants' => 10,
            'start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->subDays(2)->toDateString(),
            'start_time' => '10:00', 'end_time' => '12:00', 'venue' => [$venue],
            'equipment' => array_keys($equipment), 'equipment_quantities' => $equipment,
            'equipment_returned_status' => $returned,
            'equipment_returned_items' => $returned ? [['equipment' => $equipment]] : null,
            'requested_by_id' => $requester->id, 'status' => 'approved',
        ]);
    }

    public function test_requestor_sees_only_their_own_completed_reservations_with_their_columns(): void
    {
        $this->actingAs($this->student)->get(route('history.index'))->assertOk()
            ->assertSee('data-history-role="requestor"', false)
            ->assertSee('Your completed reservations.')
            ->assertSee('HIST-STU-GYM')->assertSee('HIST-STU-PROJ')->assertDontSee('HIST-OUT-HALL')
            ->assertSee('Equipment: Returned')
            ->assertSee('With borrowed equipment')
            ->assertDontSee('>Requester</th>', false)
            ->assertSee(route('request.show', $this->studentGym->id), false);
    }

    public function test_venue_and_equipment_custodians_see_their_assignments(): void
    {
        $this->actingAs($this->venueCustodian)->get(route('history.index'))->assertOk()
            ->assertSee('data-history-role="custodian"', false)
            ->assertSee('facilities: Gymnasium')
            ->assertSee('HIST-STU-GYM')->assertDontSee('HIST-OUT-HALL')->assertDontSee('HIST-STU-PROJ')
            ->assertSee('Your assignment')->assertSee('Student Requester');

        $this->actingAs($this->equipmentCustodian)->get(route('history.index'))->assertOk()
            ->assertSee('equipment: Projector')
            ->assertSee('HIST-STU-PROJ')->assertDontSee('HIST-STU-GYM')->assertDontSee('HIST-OUT-HALL');
    }

    public function test_supply_office_and_admin_see_all_records_with_administrative_columns(): void
    {
        foreach (['supply_office', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get(route('history.index'))->assertOk()
                ->assertSee('data-history-role="supply"', false)
                ->assertSee('HIST-STU-GYM')->assertSee('HIST-OUT-HALL')->assertSee('HIST-STU-PROJ')
                ->assertSee('>Category</th>', false)->assertSee('Outsider (IGP) reservations');
        }

        $this->actingAs(User::factory()->create(['role' => 'supply_office']))->get(route('history.index', ['category' => 'outsider']))->assertOk()
            ->assertSee('HIST-OUT-HALL')->assertDontSee('HIST-STU-GYM');
    }

    public function test_igp_sees_outsider_records_and_can_open_them(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'igp']))->get(route('history.index'))->assertOk()
            ->assertSee('data-history-role="igp"', false)
            ->assertSee('HIST-OUT-HALL')->assertDontSee('HIST-STU-GYM')
            ->assertSee('>Client</th>', false)->assertSee('Clients served');
    }

    public function test_search_by_reference_or_activity_and_the_two_empty_states(): void
    {
        $this->actingAs($this->student)->get(route('history.index', ['search' => 'HIST-STU-GYM']))->assertOk()
            ->assertSee('HIST-STU-GYM')->assertDontSee('HIST-STU-PROJ');
        $this->actingAs($this->student)->get(route('history.index', ['search' => 'Film Showing']))->assertOk()
            ->assertSee('HIST-STU-PROJ')->assertDontSee('HIST-STU-GYM');

        $this->actingAs($this->student)->get(route('history.index', ['search' => 'no such reservation']))->assertOk()
            ->assertSee('data-history-empty="filtered"', false)
            ->assertSee('No reservations match your search or filters')
            ->assertSee('Clear search and filters');

        $newcomer = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->actingAs($newcomer)->get(route('history.index'))->assertOk()
            ->assertSee('data-history-empty="none"', false)
            ->assertSee('No reservation history yet')
            ->assertDontSee('Clear search and filters');
    }
}
