<?php

namespace Tests\Feature;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-06: the calendar events feed - multi-day end datetime from end_date, whole-day
 * reservations as 8:00 AM-5:00 PM timed events, and never an end before the start.
 */
class CalendarFeedDatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'username' => config('pitfr.final_approver_username')]);
        Venue::create(['name' => 'Covered Court', 'capacity' => 500, 'custodian_id' => User::factory()->create(['role' => 'custodian-venue'])->id, 'is_active' => true]);
    }

    private function reservation(array $extra = []): FacilityRequest
    {
        $request = FacilityRequest::create(array_merge([
            'control_number' => 'FER-CAL-' . random_int(1000, 9999),
            'date_requested' => '2026-11-20',
            'department' => 'Arts',
            'name_of_activity' => 'VOICETALAGTASAN 2026',
            'expected_participants' => 100,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-09',
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'venue' => ['Covered Court'],
            'equipment' => [],
            'requested_by_id' => User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student'])->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'supply_office_review_status' => 'confirmed',
        ], $extra));
        $request->syncRelationalItems();

        return $request->fresh();
    }

    private function feedEvent(FacilityRequest $request): array
    {
        $events = $this->actingAs($this->admin)->getJson(route('calendar.events'))->assertOk()->json();
        $event = collect($events)->first(fn ($e) => ($e['extendedProps']['facilityRequestId'] ?? null) === $request->id);
        $this->assertNotNull($event, 'The reservation is in the feed.');

        return $event;
    }

    public function test_a_multi_day_event_ends_on_its_end_date(): void
    {
        $event = $this->feedEvent($this->reservation());

        $this->assertSame('2026-12-07T08:00:00', $event['start']);
        $this->assertSame('2026-12-09T17:00:00', $event['end']);
        $this->assertFalse($event['allDay']);
    }

    public function test_a_multi_day_event_still_ends_on_its_end_date_when_the_venue_row_has_no_end_date(): void
    {
        $request = $this->reservation();
        \Illuminate\Support\Facades\DB::table('request_venues')->where('facility_request_id', $request->id)->update(['end_date' => null]);

        $event = $this->feedEvent($request->fresh());

        $this->assertSame('2026-12-09T17:00:00', $event['end']);
    }

    public function test_whole_day_reservations_are_8_am_to_5_pm_timed_events(): void
    {
        $request = $this->reservation(['reservation_duration' => 'whole_day', 'start_time' => null, 'end_time' => '00:00:00']);

        $event = $this->feedEvent($request);

        $this->assertSame('2026-12-07T08:00:00', $event['start']);
        $this->assertSame('2026-12-09T17:00:00', $event['end']);
        $this->assertFalse($event['allDay'], 'Whole-day = 8:00 AM-5:00 PM, not an all-day event.');
        $this->assertSame('08:00:00', $event['extendedProps']['time']);
        $this->assertSame('17:00:00', $event['extendedProps']['endTime']);
    }

    public function test_the_feed_never_returns_an_end_before_the_start(): void
    {
        $this->reservation(['control_number' => 'FER-CAL-A']);
        $this->reservation(['control_number' => 'FER-CAL-B', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '09:00:00', 'end_time' => '11:00:00']);
        $this->reservation(['control_number' => 'FER-CAL-C', 'reservation_duration' => 'whole_day', 'start_time' => null, 'end_time' => null]);

        foreach ($this->actingAs($this->admin)->getJson(route('calendar.events'))->json() as $event) {
            $this->assertGreaterThanOrEqual($event['start'], $event['end'], $event['title']);
        }
    }
}
