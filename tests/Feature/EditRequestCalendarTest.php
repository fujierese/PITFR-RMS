<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\Holiday;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DEC15-003: editing a request opens the full Edit Request page (calendar, live summary
 * and availability checks), the request's own booking is not reported as a conflict,
 * and a real conflict is shown as "Schedule Conflict Detected" until it is resolved.
 */
class EditRequestCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $requestor;
    private string $start;
    private string $end;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Holiday::query()->delete();
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        Venue::create(['name' => 'Balay Alumni', 'capacity' => 300, 'custodian_id' => $custodian->id, 'is_active' => true]);
        Equipment::create(['name' => 'Tables', 'quantity' => 20, 'quantity_available' => 20, 'custodian_id' => User::factory()->create(['role' => 'custodian-equipment'])->id, 'is_active' => true]);
        $this->requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->start = now()->addDays(8)->toDateString();
        $this->end = now()->addDays(9)->toDateString();
    }

    private function payload(string $start, string $end, array $overrides = []): array
    {
        return array_replace_recursive([
            'department' => 'IT',
            'request_context' => 'personal',
            'name_of_activity' => 'Alumni Night',
            'purpose' => 'Homecoming',
            'expected_participants' => 80,
            'venue' => ['Balay Alumni'],
            'venue_schedules' => ['Balay Alumni' => ['start_date' => $start, 'end_date' => $end, 'start_time' => '09:00', 'end_time' => '12:00', 'reservation_duration' => 'specific_time']],
            'venue_equipment' => ['Balay Alumni' => ['Tables']],
            'venue_equipment_quantities' => ['Balay Alumni' => ['Tables' => 4]],
        ], $overrides);
    }

    private function submitted(): FacilityRequest
    {
        $this->actingAs($this->requestor)->post(route('requestor.store'), $this->payload($this->start, $this->end, [
            'activity_proposal_file' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
            'proposal_submission_type' => 'final',
        ]))->assertSessionHasNoErrors();

        return FacilityRequest::query()->where('requested_by_id', $this->requestor->id)->sole();
    }

    /** An approved booking by someone else at the same facility and time. */
    private function approvedBookingOver(FacilityRequest $request): FacilityRequest
    {
        $other = $request->replicate(['control_number']);
        $other->forceFill([
            'control_number' => 'FER-OTHER-' . random_int(1000, 9999),
            'requested_by_id' => User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty'])->id,
            'status' => 'approved', 'venue_status' => 'approved', 'supply_office_review_status' => 'confirmed', 'equipment_status' => 'approved',
        ])->save();
        $other->syncRelationalItems();

        return $other;
    }

    private function availability(?int $excludeId, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->requestor)->getJson(route('requestor.venue.availability', array_filter([
            'venues' => ['Balay Alumni'],
            'start_date' => $this->start, 'end_date' => $this->end,
            'start_time' => '09:00', 'end_time' => '12:00', 'reservation_duration' => 'specific_time',
            'exclude_request_id' => $excludeId,
        ])))->assertOk()->json('venues.0');
    }

    public function test_my_requests_edit_opens_the_full_edit_page_instead_of_an_inline_copy(): void
    {
        $request = $this->submitted();

        $html = $this->actingAs($this->requestor)->get(route('requestor.index', ['tab' => 'requests']))->assertOk()->getContent();
        $this->assertStringContainsString('href="' . route('requestor.edit', $request->id) . '" data-edit-link', $html);
        $this->assertStringNotContainsString('data-edit-url', $html, 'The inline editor that copied only the <form> is gone.');
        $this->assertStringNotContainsString('request-inline-editor', $html);
    }

    public function test_edit_page_has_one_form_one_calendar_and_the_saved_selection(): void
    {
        $request = $this->submitted();

        $html = $this->actingAs($this->requestor)->get(route('requestor.edit', $request))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'id="request-form"'));
        $this->assertSame(1, substr_count($html, 'id="venue-calendar-modal"'));
        $this->assertSame(1, substr_count($html, 'id="summary-venue"'));
        $this->assertStringContainsString('data-open-venue-calendar', $html);
        $this->assertStringContainsString('Choose date on calendar', $html);
        $this->assertStringContainsString('data-exclude-request-id="' . $request->id . '"', $html);
        // The saved facility, dates, times, equipment and document are pre-filled.
        $this->assertMatchesRegularExpression('/name="venue\[\]" value="Balay Alumni"\s+checked/', $html);
        $this->assertStringContainsString('value="' . $this->start . '"', $html);
        $this->assertStringContainsString('value="' . $this->end . '"', $html);
        $this->assertMatchesRegularExpression('/name="venue_equipment_quantities\[Balay Alumni\]\[Tables\]"[^>]*value="4"/', $html);
        $this->assertMatchesRegularExpression('/id="activity_proposal_file"[^>]*data-kept="1"/', $html);
        // No conflict: the indicator is present but hidden.
        $this->assertMatchesRegularExpression('/<div data-edit-conflict-banner role="alert" class="hidden /', $html);
    }

    public function test_the_requests_own_booking_is_not_a_conflict_while_editing(): void
    {
        $request = $this->submitted();

        // Without exclusion the request overlaps itself (a pending request at that time).
        $this->assertSame('pending_conflict', $this->availability(null)['status']);
        $this->assertSame('available', $this->availability($request->id)['status']);

        // Only the requestor's own request can be excluded.
        $stranger = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->assertSame('pending_conflict', $this->availability($request->id, $stranger)['status']);
    }

    public function test_conflict_is_flagged_and_resolved_by_choosing_another_date(): void
    {
        $request = $this->submitted();
        $other = $this->approvedBookingOver($request);

        // The edit page opens with the conflict indicator and a calendar shortcut.
        $html = $this->actingAs($this->requestor)->get(route('requestor.edit', $request))->assertOk()->getContent();
        $this->assertStringContainsString('Schedule Conflict Detected', $html);
        $this->assertMatchesRegularExpression('/<div data-edit-conflict-banner role="alert" class=" mb-4/', $html);
        $this->assertStringContainsString('data-edit-conflict-calendar="Balay Alumni"', $html);
        $this->assertSame('unavailable', $this->availability($request->id)['status']);

        // Saving the conflicting schedule is refused.
        $this->actingAs($this->requestor)->put(route('requestor.update', $request), $this->payload($this->start, $this->end, [
            'form_version' => \App\Http\Controllers\RequestorController::editFormVersion($request->fresh()),
        ]))->assertSessionHasErrors();
        $this->assertSame($this->start, $request->fresh()->start_date->toDateString());

        // A free date is saved, still pending (no step is skipped), and reloads in Edit.
        $newStart = now()->addDays(15)->toDateString();
        $newEnd = now()->addDays(16)->toDateString();
        $this->actingAs($this->requestor)->put(route('requestor.update', $request), $this->payload($newStart, $newEnd, [
            'form_version' => \App\Http\Controllers\RequestorController::editFormVersion($request->fresh()),
        ]))->assertSessionHasNoErrors();
        $fresh = $request->fresh();
        $this->assertSame($newStart, $fresh->start_date->toDateString());
        $this->assertSame($newEnd, $fresh->end_date->toDateString());
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('pending', $fresh->venue_status);
        $this->assertSame(['Balay Alumni'], $fresh->getVenueNames());

        $html = $this->actingAs($this->requestor)->get(route('requestor.edit', $request))->assertOk()->getContent();
        $this->assertStringContainsString('value="' . $newStart . '"', $html);
        $this->assertStringContainsString('value="' . $newEnd . '"', $html);
        $this->assertMatchesRegularExpression('/<div data-edit-conflict-banner role="alert" class="hidden/', $html);
        $this->assertSame('approved', $other->fresh()->status, 'The other booking is untouched.');
    }

    public function test_create_request_form_keeps_its_calendar(): void
    {
        $html = $this->actingAs($this->requestor)->get(route('requestor.index', ['tab' => 'create']))->assertOk()->getContent();
        $this->assertStringContainsString('data-open-venue-calendar', $html);
        $this->assertSame(1, substr_count($html, 'id="venue-calendar-modal"'));
        $this->assertStringNotContainsString('<div data-edit-conflict-banner', $html);
        $this->assertStringContainsString('data-exclude-request-id=""', $html);
    }
}
