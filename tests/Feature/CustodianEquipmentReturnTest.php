<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * FIX-003-DEC11: Custodian Return Equipment.
 *  - Only equipment issued on the reservation and assigned to the custodian is processed (no
 *    "Undefined array key" for assigned-but-not-issued items such as a venue's Sound System).
 *  - Available to Return = issued on the reservation - previously returned/missing, never
 *    general inventory availability.
 */
class CustodianEquipmentReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $custodian;
    private User $chairCustodian;
    private User $requester;
    private Equipment $soundSystem;
    private Equipment $wirelessMics;
    private Equipment $chairs;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2030-05-04 12:00:00'));

        $this->custodian = User::factory()->create(['role' => 'custodian-equipment', 'name' => 'Sound Custodian']);
        $this->chairCustodian = User::factory()->create(['role' => 'custodian-equipment', 'name' => 'Chair Custodian']);
        $this->requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);

        // Four categories assigned to one custodian; the reservation only borrows two items.
        $this->soundSystem = Equipment::factory()->create(['name' => 'Sound System', 'custodian_id' => $this->custodian->id, 'quantity' => 4, 'quantity_available' => 3]);
        $this->wirelessMics = Equipment::factory()->create(['name' => 'Wireless Microphones', 'custodian_id' => $this->custodian->id, 'quantity' => 6, 'quantity_available' => 4]);
        Equipment::factory()->create(['name' => 'Non-Wireless Mics', 'custodian_id' => $this->custodian->id, 'quantity' => 4, 'quantity_available' => 4]);
        Equipment::factory()->create(['name' => 'Lights', 'custodian_id' => $this->custodian->id, 'quantity' => 8, 'quantity_available' => 8]);
        $this->chairs = Equipment::factory()->create(['name' => 'Monobloc Chairs', 'custodian_id' => $this->chairCustodian->id, 'quantity' => 100, 'quantity_available' => 50]);
        Venue::create(['name' => 'Balay Alumni', 'capacity' => 200, 'custodian_id' => User::factory()->create(['role' => 'custodian-venue'])->id, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reservation(array $extra = []): FacilityRequest
    {
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-RET-' . random_int(1000, 9999),
            'date_requested' => '2030-04-20',
            'department' => 'IT',
            'name_of_activity' => 'Alumni Night',
            'expected_participants' => 100,
            'start_date' => '2030-05-01',
            'end_date' => '2030-05-01',
            'start_time' => '09:00',
            'end_time' => '17:00',
            // Balay Alumni comes with a Sound System (venue-included, not issued/lent).
            'venue' => ['Balay Alumni'],
            'equipment' => ['Wireless Microphones', 'Monobloc Chairs'],
            'equipment_quantities' => ['Wireless Microphones' => 2, 'Monobloc Chairs' => 50],
            'requested_by_id' => $this->requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
        ], $extra));
        $request->syncRelationalItems();

        return $request->fresh();
    }

    public function test_only_issued_equipment_assigned_to_the_custodian_is_returnable(): void
    {
        $request = $this->reservation();

        // The custodian is assigned the venue's Sound System on this request, but it was never lent.
        $this->assertArrayHasKey('Sound System', $request->getAssignedEquipmentForCustodian($this->custodian->id));

        $returnable = $request->getReturnableEquipmentForCustodian($this->custodian->id);
        $this->assertSame([$this->wirelessMics->id], array_keys($returnable));
        $this->assertSame(['name' => 'Wireless Microphones', 'issued' => 2, 'outstanding' => 2], array_intersect_key($returnable[$this->wirelessMics->id], array_flip(['name', 'issued', 'outstanding'])));
        $this->assertSame([$this->chairs->id], array_keys($request->getReturnableEquipmentForCustodian($this->chairCustodian->id)));

        $page = $this->actingAs($this->custodian)->get(route('request.show', $request))->assertOk();
        $page->assertSee('equipment[' . $this->wirelessMics->id . ']', false)
            ->assertDontSee('equipment[' . $this->soundSystem->id . ']', false)
            ->assertDontSee('equipment[' . $this->chairs->id . ']', false)
            ->assertSee('Available to return');
    }

    public function test_saving_a_return_record_no_longer_fails_on_assigned_but_not_issued_equipment(): void
    {
        $request = $this->reservation();

        $this->actingAs($this->custodian)
            ->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = $request->fresh();
        $this->assertSame('partial', $fresh->equipment_returned_status);
        $this->assertSame(['equipment' => ['Wireless Microphones' => 1]], array_intersect_key($fresh->equipment_returned_items[(string) $this->custodian->id], ['equipment' => 1]));
        $this->assertArrayNotHasKey('Sound System', $fresh->equipment_returned_items[(string) $this->custodian->id]['equipment']);
        $this->assertSame(5, $this->wirelessMics->fresh()->quantity_available);
        $this->assertSame(3, $this->soundSystem->fresh()->quantity_available, 'Unissued equipment inventory is untouched');

        // Names are still accepted (API / older clients), but never an item that was not issued.
        $this->post(route('custodian.return', $request), ['equipment' => ['Sound System' => 1]])
            ->assertSessionHasErrors('return');
        $this->assertStringContainsString('was not issued on this reservation', session('errors')->first('return'));
        $this->post(route('custodian.return', $request), ['equipment' => [$this->chairs->id => 1]])
            ->assertSessionHasErrors('return');
    }

    public function test_partial_then_full_return_with_previous_returns_and_zero_remaining(): void
    {
        $request = $this->reservation();
        $this->actingAs($this->custodian);

        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1]])->assertSessionHasNoErrors();
        $item = $request->fresh()->getReturnableEquipmentForCustodian($this->custodian->id)[$this->wirelessMics->id];
        $this->assertSame([1, 1], [$item['returned'], $item['outstanding']]);

        $this->get(route('request.show', $request))->assertOk()
            ->assertSee('min="1" max="2"', false);

        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 2]])->assertSessionHasNoErrors();
        $fresh = $request->fresh();
        $this->assertSame(0, $fresh->getReturnableEquipmentForCustodian($this->custodian->id)[$this->wirelessMics->id]['outstanding']);
        $this->assertSame(6, $this->wirelessMics->fresh()->quantity_available);
        $this->assertSame('partial', $fresh->equipment_returned_status, 'Chairs (other custodian) are still out');

        $this->get(route('request.show', $request))->assertOk()
            ->assertDontSee('Record equipment return')
            ->assertSee('Nothing remains to return');
    }

    public function test_returning_more_than_issued_or_negative_is_refused(): void
    {
        $request = $this->reservation();
        $this->actingAs($this->custodian);

        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 3]])
            ->assertSessionHasErrors('return');
        $this->assertStringContainsString('cannot exceed the 2 issued on this reservation', session('errors')->first('return'));
        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => -1]])
            ->assertSessionHasErrors();
        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1], 'missing_quantity' => [$this->wirelessMics->id => 2]])
            ->assertSessionHasErrors('return');

        $this->assertNull($request->fresh()->equipment_returned_status);
        $this->assertSame(4, $this->wirelessMics->fresh()->quantity_available);
    }

    public function test_repeated_submissions_do_not_duplicate_records_or_inventory(): void
    {
        $request = $this->reservation();
        $this->actingAs($this->custodian);

        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1]])->assertSessionHasNoErrors();
        $this->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1]])
            ->assertSessionHasErrors('return');
        $this->assertStringContainsString('already recorded', session('errors')->first('return'));

        $this->assertSame(5, $this->wirelessMics->fresh()->quantity_available, 'Inventory adjusted exactly once');
        $this->assertSame(1, $request->fresh()->histories()->where('action', 'equipment_returned')->count());
    }

    public function test_different_custodians_return_their_own_items(): void
    {
        $request = $this->reservation();

        $this->actingAs($this->chairCustodian)
            ->post(route('custodian.return', $request), ['equipment' => [$this->chairs->id => 50]])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->chairCustodian)
            ->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 1]])
            ->assertSessionHasErrors('return');

        $this->actingAs($this->custodian)
            ->post(route('custodian.return', $request), ['equipment' => [$this->wirelessMics->id => 2]])
            ->assertSessionHasNoErrors();

        $fresh = $request->fresh();
        $this->assertSame('fulfilled', $fresh->equipment_returned_status);
        $this->assertSame(100, $this->chairs->fresh()->quantity_available);
        $this->assertSame(6, $this->wirelessMics->fresh()->quantity_available);
    }

    public function test_equipment_page_available_to_return_comes_from_the_reservation_not_inventory(): void
    {
        // Inventory says nothing is out for Wireless Microphones (Total 6 / Available 6), yet 2 were issued.
        $this->wirelessMics->update(['quantity_available' => 6]);
        $request = $this->reservation();
        $this->actingAs($this->custodian);

        $page = $this->get(route('custodian.equipment'))->assertOk();
        $page->assertSee('Return Wireless Microphones')
            ->assertSee($request->control_number)
            ->assertSee('name="facility_request_id" value="' . $request->id . '"', false)
            ->assertSee('min="1" max="2"', false);
        // One heading per return panel ("Return <item>"), no stacked "Return Equipment / Equipment".
        preg_match('/data-return-panel="' . $this->wirelessMics->id . '">(.*?)<\/form>/s', $page->getContent(), $panel);
        $this->assertStringContainsString('Return Wireless Microphones</h4>', $panel[1]);
        $this->assertStringNotContainsString('>Equipment</label>', $panel[1]);
        $this->assertStringNotContainsString('>Return Equipment</h4>', $page->getContent());
        // Sound System (Total 4 / Available 3) was not issued on any ended reservation: nothing to return.
        $this->assertStringContainsString('No ended reservation has Sound System issued to you', $page->getContent());
        $this->assertStringNotContainsString('max="0"', $page->getContent());

        $this->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $request->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertRedirect(route('custodian.equipment'))->assertSessionHasNoErrors();

        $item = $request->fresh()->getReturnableEquipmentForCustodian($this->custodian->id)[$this->wirelessMics->id];
        $this->assertSame([1, 1], [$item['returned'], $item['outstanding']]);
        $this->assertSame(6, $this->wirelessMics->fresh()->quantity_available, 'Never above the total quantity');

        $this->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $request->id,
            'quantity_returned' => 2,
            'condition' => 'good',
        ])->assertSessionHasErrors(['quantity_returned'], null, 'return_' . $this->wirelessMics->id);
        $this->assertStringContainsString('Only 1 Wireless Microphones can still be returned', session('errors')->getBag('return_' . $this->wirelessMics->id)->first());

        $this->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $request->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertSessionHasNoErrors();
        $this->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $request->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertSessionHasErrors(['quantity_returned'], null, 'return_' . $this->wirelessMics->id);
        $this->assertStringContainsString('Nothing remains to return', session('errors')->getBag('return_' . $this->wirelessMics->id)->first());

        // Sound System cannot be "returned" against a reservation that never issued it.
        $this->post(route('custodian.equipment.return', $this->soundSystem), [
            'facility_request_id' => $request->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertSessionHasErrors(['quantity_returned'], null, 'return_' . $this->soundSystem->id);
        $this->assertSame(3, $this->soundSystem->fresh()->quantity_available);
    }

    public function test_equipment_page_return_respects_assignment_and_event_end(): void
    {
        $upcoming = $this->reservation(['start_date' => '2030-05-10', 'end_date' => '2030-05-10']);

        $page = $this->actingAs($this->custodian)->get(route('custodian.equipment'))->assertOk();
        $page->assertDontSee($upcoming->control_number);

        $this->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $upcoming->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertSessionHasErrors(['quantity_returned'], null, 'return_' . $this->wirelessMics->id);

        // Another custodian's equipment is still forbidden.
        $this->actingAs($this->chairCustodian)->post(route('custodian.equipment.return', $this->wirelessMics), [
            'facility_request_id' => $upcoming->id,
            'quantity_returned' => 1,
            'condition' => 'good',
        ])->assertForbidden();
    }
}
