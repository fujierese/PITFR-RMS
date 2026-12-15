<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Support\CustodialEndorsements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * FIX-004-DEC11: equipment verification is derived from the reservation's own items and their
 * custodian assignments; the Custodial Endorsement Summary, Workflow Progress and Final Approval all
 * read the same records; the summary is grouped by custodian; Activity History is collapsible.
 */
class WorkflowEndorsementSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $venueCustodian;
    private User $rogelio;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['pitfr.final_approver_username' => 'asala@gmail.com']);

        $this->requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->venueCustodian = User::factory()->create(['role' => 'custodian-venue', 'name' => 'Arlene Sala']);
        $this->rogelio = User::factory()->create(['role' => 'custodian-equipment', 'name' => 'Rogelio Guillemer']);
        $this->admin = User::factory()->create(['role' => 'admin', 'username' => 'asala@gmail.com']);

        // Balay Alumni comes with Sound System, Aircon and Chairs.
        Venue::create(['name' => 'Balay Alumni', 'capacity' => 200, 'custodian_id' => $this->venueCustodian->id, 'is_active' => true]);
        foreach (['Sound System', 'Wireless Microphones', 'Non-Wireless Microphones', 'Lights', 'Amplifier'] as $name) {
            Equipment::factory()->create(['name' => $name, 'custodian_id' => $this->rogelio->id, 'quantity' => 10, 'quantity_available' => 10]);
        }
    }

    private function reservation(array $extra = []): FacilityRequest
    {
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-SYNC-' . random_int(10000, 99999),
            'date_requested' => now()->toDateString(),
            'department' => 'IT',
            'name_of_activity' => 'Alumni Night',
            'expected_participants' => 100,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'venue' => ['Balay Alumni'],
            'equipment' => ['Wireless Microphones'],
            'equipment_quantities' => ['Wireless Microphones' => 2],
            'requested_by_id' => $this->requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'pending',
            'priority' => 'regular',
        ], $extra));
        $request->syncRelationalItems();

        return $request->fresh();
    }

    public function test_only_this_reservations_items_require_endorsements(): void
    {
        $request = $this->reservation();

        $rows = collect($request->getRequiredEquipmentEndorsements())->keyBy('item');
        // Sound System comes with the venue but has a custodian; Aircon/Chairs have none (covered by the venue).
        $this->assertEqualsCanonicalizing(['Sound System', 'Wireless Microphones'], $rows->keys()->all());
        $this->assertSame('venue', $rows['Sound System']['source']);
        $this->assertSame('requested', $rows['Wireless Microphones']['source']);
        $this->assertSame([$this->rogelio->id], $rows['Sound System']['custodian_ids']);
        $this->assertSame('pending', $request->derivedEquipmentReviewStatus());

        // Lights, Amplifier and Non-Wireless Microphones are assigned to Rogelio but not in this reservation.
        $group = collect(CustodialEndorsements::groups($request))->firstWhere('user_id', $this->rogelio->id);
        $this->assertEqualsCanonicalizing(
            ['Sound System (provided with facility)', 'Wireless Microphones'],
            array_column($group['roles'][CustodialEndorsements::EQUIPMENT], 'label')
        );
    }

    public function test_one_custodian_approving_does_not_complete_equipment_review_while_another_is_pending(): void
    {
        $chairCustodian = User::factory()->create(['role' => 'custodian-equipment', 'name' => 'Chair Keeper']);
        Equipment::factory()->create(['name' => 'Monobloc Chairs', 'custodian_id' => $chairCustodian->id, 'quantity' => 100, 'quantity_available' => 100]);
        $request = $this->reservation([
            'equipment' => ['Wireless Microphones', 'Monobloc Chairs'],
            'equipment_quantities' => ['Wireless Microphones' => 2, 'Monobloc Chairs' => 20],
        ]);

        $request->update(['equipment_custodian_statuses' => [(string) $this->rogelio->id => 'approved']]);
        $request->recomputeEquipmentStatus();
        $this->assertSame('pending', $request->fresh()->equipment_status);
        $this->assertSame(['Monobloc Chairs'], $request->fresh()->pendingEquipmentEndorsementItems());

        // The calendar shortcut records only that custodian's endorsement.
        $fresh = $this->reservation([
            'equipment' => ['Wireless Microphones', 'Monobloc Chairs'],
            'equipment_quantities' => ['Wireless Microphones' => 2, 'Monobloc Chairs' => 20],
            'supply_office_review_status' => 'confirmed',
        ]);
        $this->actingAs($this->rogelio)
            ->postJson(route('calendar.approve', ['id' => $fresh->id]), ['type' => 'equipment'])
            ->assertOk();
        $this->assertSame('pending', $fresh->fresh()->equipment_status);
        $this->assertSame('approved', $fresh->fresh()->equipment_custodian_statuses[(string) $this->rogelio->id]);

        $this->actingAs($chairCustodian)
            ->postJson(route('calendar.approve', ['id' => $fresh->id]), ['type' => 'equipment'])
            ->assertOk();
        $this->assertSame('approved', $fresh->fresh()->equipment_status);
    }

    public function test_summary_groups_one_person_with_venue_and_equipment_responsibilities(): void
    {
        // Arlene is both the venue custodian and the custodian of the venue's Sound System.
        $arlene = User::factory()->create(['role' => 'custodian', 'name' => 'Arlene Both']);
        Venue::query()->update(['custodian_id' => $arlene->id]);
        Equipment::query()->where('name', 'Sound System')->update(['custodian_id' => $arlene->id]);
        $request = $this->reservation(['supply_office_review_status' => 'confirmed']);

        $groups = collect(CustodialEndorsements::groups($request));
        $this->assertSame(1, $groups->where('user_id', $arlene->id)->count(), 'One entry per custodian');
        $group = $groups->firstWhere('user_id', $arlene->id);
        $this->assertSame('approved', $group['role_status'][CustodialEndorsements::VENUE]);
        $this->assertSame('pending', $group['role_status'][CustodialEndorsements::EQUIPMENT]);
        $this->assertSame('pending', $group['status'], 'Pending while any required endorsement is pending');

        // The summary is shown to the Supply Office.
        $page = $this->actingAs(User::factory()->create(['role' => 'supply_office']))->get(route('request.show', $request))->assertOk();
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-endorsement-custodian="' . $arlene->id . '"'));
        $this->assertSame(1, substr_count($html, 'data-endorsement-custodian="' . $this->rogelio->id . '"'));
        $page->assertSee('Facility: Balay Alumni')
            ->assertSee('Sound System (provided with facility)')
            ->assertSee('data-step="equipment" data-step-status="pending"', false);

        $request->update(['equipment_custodian_statuses' => [(string) $arlene->id => 'approved', (string) $this->rogelio->id => 'approved']]);
        $request->recomputeEquipmentStatus();
        $group = collect(CustodialEndorsements::groups($request->fresh()))->firstWhere('user_id', $arlene->id);
        $this->assertSame('approved', $group['status']);
    }

    public function test_workflow_progress_and_final_approval_ignore_a_stale_equipment_status(): void
    {
        // The stored column says approved, but Rogelio has not endorsed anything.
        $request = $this->reservation(['equipment_status' => 'approved']);

        $page = $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk();
        $page->assertSee('data-step="equipment" data-step-status="pending"', false)
            ->assertSee('Waiting for Equipment Custodian endorsement: Rogelio Guillemer');
        $this->assertStringNotContainsString('data-step="equipment" data-step-status="approved"', $page->getContent());

        $this->actingAs($this->admin)
            ->postJson(route('request.supply.final-approval', $request))
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Cannot finalize approval: Equipment Review is incomplete.')
                && str_contains($message, 'Sound System') && str_contains($message, 'Wireless Microphones'));
        $this->assertSame('pending', $request->fresh()->status);

        // Once every required endorsement exists, Final Approval goes through.
        $request->update(['equipment_custodian_statuses' => [(string) $this->rogelio->id => 'approved']]);
        $request->recomputeEquipmentStatus();
        $this->actingAs($this->admin)
            ->postJson(route('request.supply.final-approval', $request))
            ->assertOk();
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_only_the_designated_approver_can_finalize(): void
    {
        $request = $this->reservation(['equipment_custodian_statuses' => []]);
        $request->update(['equipment_custodian_statuses' => [(string) $this->rogelio->id => 'approved']]);
        $request->recomputeEquipmentStatus();

        foreach ([
            User::factory()->create(['role' => 'igp']),
            User::factory()->create(['role' => 'supply_office']),
            $this->rogelio,
            $this->requester,
        ] as $user) {
            $this->actingAs($user)->postJson(route('request.supply.final-approval', $request))->assertForbidden();
        }
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_accepting_a_suggested_schedule_reopens_venue_equipment_endorsements(): void
    {
        $request = $this->reservation([
            'equipment' => [],
            'equipment_quantities' => [],
            'venue_status' => 'needs_reschedule',
            'equipment_custodian_statuses' => [],
        ]);
        $request->update(['equipment_custodian_statuses' => [(string) $this->rogelio->id => 'approved']]);
        $request->recomputeEquipmentStatus();
        $this->assertSame('approved', $request->fresh()->equipment_status);

        $newDate = now()->addDays(8)->toDateString();
        $revision = $request->revisionHistories()->create([
            'revised_by_id' => $this->venueCustodian->id,
            'old_start_date' => $request->start_date,
            'old_end_date' => $request->end_date,
            'old_start_time' => $request->start_time,
            'old_end_time' => $request->end_time,
            'old_venue' => ['Balay Alumni'],
            'old_equipment' => [],
            'old_equipment_quantities' => [],
            'new_start_date' => $newDate,
            'new_end_date' => $newDate,
            'new_start_time' => '13:00',
            'new_end_time' => '16:00',
            'new_venue' => ['Balay Alumni'],
            'new_equipment' => [],
            'new_equipment_quantities' => [],
            'revision_reason' => 'Venue unavailable in the morning.',
            'status' => 'pending',
            'response_deadline_at' => now()->addDay(),
            'affected_user_ids' => [$this->requester->id],
            'responses' => [(string) $this->requester->id => 'pending'],
        ]);
        $historyBefore = $request->histories()->count();

        $this->actingAs($this->requester)
            ->from(route('request.show', $request))
            ->post(route('request.revision.respond', [$request, $revision]), ['response' => 'accept'])
            ->assertSessionHasNoErrors();

        $fresh = $request->fresh();
        $this->assertSame($newDate, $fresh->start_date->toDateString());
        $this->assertSame('pending', $fresh->status);
        // Previously "no requested equipment" forced equipment_status=approved here.
        $this->assertSame('pending', $fresh->equipment_status);
        $this->assertSame(['Sound System'], $fresh->pendingEquipmentEndorsementItems());
        $this->assertGreaterThan($historyBefore, $fresh->histories()->count(), 'History is appended, never replaced');
    }

    public function test_outsider_and_internal_workflows_show_their_own_sequence(): void
    {
        $internal = $this->reservation();
        $this->actingAs($this->requester)->get(route('request.show', $internal))->assertOk()
            ->assertDontSee('data-step="igp_review"', false)
            ->assertDontSee('data-step="igp_coordination"', false);

        $outsider = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);
        $inquiry = $this->reservation(['requested_by_id' => $outsider->id, 'outsider_stage' => 'custodian_review', 'venue_status' => 'pending']);
        $html = $this->actingAs($outsider)->get(route('request.show', $inquiry))->assertOk()->getContent();
        // DEC15-001 §5: Submitted → Facility → Supply Office Availability → (Equipment) → Final Approval → IGP Coordination → Confirmed.
        $order = array_map(fn ($key) => strpos($html, 'data-step="' . $key . '"'), ['submitted', 'venue', 'supply_office', 'equipment', 'approval', 'igp_coordination', 'confirmed']);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'Submitted → Facility → Supply Office → Equipment → Final Approval → IGP Coordination → Confirmed');
        $this->assertStringNotContainsString('data-step="igp_review"', $html);
        $this->assertStringContainsString('data-step="submitted" data-step-status="approved"', $html);
        $this->assertStringContainsString('data-step="igp_coordination" data-step-status="pending"', $html);
    }

    public function test_activity_history_shows_latest_five_with_show_all_and_less(): void
    {
        $request = $this->reservation();
        foreach (range(1, 7) as $i) {
            $request->histories()->create(['action' => 'note_' . $i, 'detail' => 'Activity number ' . $i, 'occurred_at' => now()->subMinutes(10 - $i)]);
        }

        $html = $this->actingAs($this->requester)->get(route('request.show', $request))->assertOk()->getContent();
        $this->assertSame(7, substr_count($html, 'data-activity-entry'), 'Every activity stays in the page');
        $this->assertSame(2, preg_match_all('/data-activity-entry\s+data-activity-extra/', $html), 'Only the latest five are shown by default');
        $this->assertStringContainsString('data-activity-toggle', $html);
        $this->assertStringContainsString('Show all 7 activities', $html);
        $this->assertStringContainsString('data-show-less-label="Show less"', $html);
        $this->assertLessThan(strpos($html, 'Activity number 6'), strpos($html, 'Activity number 7'), 'Newest first');

        $few = $this->reservation();
        $few->histories()->create(['action' => 'note', 'detail' => 'Only one', 'occurred_at' => now()]);
        $html = $this->actingAs($this->requester)->get(route('request.show', $few))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-activity-toggle', $html);
    }
}
